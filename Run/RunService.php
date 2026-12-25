<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Run;

use Piwik\Date;
use Piwik\Db;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Plugins\FeinwerkRetroactiveGoals\BadRequest;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\ConversionWriter;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\LogReader;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\RunRepository;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Fast\ChangedVisits;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\GoalDefinition;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\Hit;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Period\AvailablePeriod;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Period\DayGuard;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Period\SiteDays;
use Piwik\Plugins\Goals\API as GoalsAPI;
use Piwik\Site;

/**
 * Starts runs and works on them in small steps, so that an open page, the hourly task and the console can take turns.
 */
class RunService
{
    /** the tracker may still be writing the latest actions and their conversions */
    private const SECONDS_BEFORE_NOW = 120;
    /** runs with a period longer than this are split by the user; it keeps the processing of reports in bounds */
    public const MAX_DAYS = 400;
    private const DAYS_PER_STEP = 30;
    public const DAYS_KEEP_PREVIEWS = 7;
    private const UNDOABLE = [Run::ADDING, Run::RECALCULATING, Run::DONE];
    private const BEFORE_ALL_DAYS = '1970-01-01 00:00:00';
    /** a step with a transaction is repeated so often at once */
    private const REPEATS = 2;
    /** but not after waiting in vain for a lock, usually 50 seconds: nobody wants to wait three times */
    private const SECONDS_TO_REPEAT = 30;

    /** @var RunRepository */
    private $runs;
    /** @var LogReader */
    private $logs;
    /** @var Scanner */
    private $scanner;
    /** @var ConversionWriter */
    private $writer;
    /** @var Recalculation */
    private $recalculation;
    /** @var AvailablePeriod */
    private $period;
    /** @var DayGuard */
    private $guard;
    /** @var RunLock */
    private $lock;
    /** @var LoggerInterface */
    private $logger;
    /** @var ChangedVisits */
    private $changedVisits;

    public function __construct(
        RunRepository $runs,
        LogReader $logs,
        Scanner $scanner,
        ConversionWriter $writer,
        Recalculation $recalculation,
        AvailablePeriod $period,
        DayGuard $guard,
        RunLock $lock,
        LoggerInterface $logger,
        ChangedVisits $changedVisits
    ) {
        $this->runs = $runs;
        $this->logs = $logs;
        $this->scanner = $scanner;
        $this->writer = $writer;
        $this->recalculation = $recalculation;
        $this->period = $period;
        $this->guard = $guard;
        $this->lock = $lock;
        $this->logger = $logger;
        $this->changedVisits = $changedVisits;
    }

    /**
     * @param array $goal the goal as Goals.getGoal returns it
     * @param string $dateFrom YYYY-MM-DD in the website's time zone
     * @param string $dateTo YYYY-MM-DD in the website's time zone, today at the latest
     */
    public function startPreview(int $idSite, array $goal, string $dateFrom, string $dateTo, string $login): Run
    {
        $definition = GoalDefinition::fromMatomo($goal);
        if ($definition->unsupportedReason() !== null) {
            throw new BadRequest("idGoal: the goal {$goal['idgoal']} cannot be calculated retroactively, its trigger is '{$definition->attribute}'. Possible are url, title, file, external_website, event_category, event_action, event_name and visit_duration.");
        }

        $timezone = Site::getTimezoneFor($idSite);
        $days = new SiteDays($timezone);
        $earliest = $this->period->getEarliestDay($idSite, $days);
        if ($earliest === null) {
            throw new BadRequest("idSite: Matomo holds no complete raw data for the website $idSite.");
        }
        self::checkPeriod($dateFrom, $dateTo, $earliest, $days->today());

        $now = Date::now();
        $run = new Run();
        $run->idSite = $idSite;
        $run->idGoal = (int) $goal['idgoal'];
        $run->goal = $definition;
        $run->timezone = $timezone;
        $run->dateFrom = $dateFrom;
        $run->dateTo = $dateTo;
        $run->tsFrom = $days->startOf($dateFrom);
        $run->tsTo = min($days->endOf($dateTo), $now->subSeconds(self::SECONDS_BEFORE_NOW)->getDatetime());
        $run->cursorTime = $run->lastActionBefore();
        $run->visitsTotal = $this->logs->countVisits($idSite, $run->tsFrom, $run->lastActionBefore());
        $run->summary = new Summary();
        $run->login = $login;
        $run->created = $now->getDatetime();
        $this->runs->add($run);
        $this->runs->deleteReplacedBy($run);

        return $run;
    }

    /**
     * Works on a run until it waits for a decision, is finished or the time is up.
     *
     * @return bool whether there is more to do for this run; false also after an error, see Run::$error
     */
    public function advance(Run $run, float $seconds): bool
    {
        if (!self::hasWork($run)) {
            return false;
        }
        if (!$this->lock->acquire($run->idSite)) {
            return true;
        }
        try {
            $this->guard->forget();
            $days = new SiteDays($run->timezone);
            $earliest = $this->period->getEarliestDay($run->idSite, $days);
            $end = null;
            do {
                if (!$this->tryStep($run, $days, $earliest)) {
                    return false;
                }
                // the first step also checks the reports of whole months, which takes a while on large websites
                $end = $end ?? microtime(true) + $seconds;
            } while (self::hasWork($run) && microtime(true) < $end);
        } finally {
            $this->lock->release($run->idSite);
        }
        return self::hasWork($run);
    }

    /**
     * Goes on with the unfinished runs of all websites, the oldest first.
     */
    public function advanceAll(float $seconds): void
    {
        $end = microtime(true) + $seconds;
        foreach ($this->runs->findByStatus(Run::WORKING) as $run) {
            $left = $end - microtime(true);
            if ($left <= 0) {
                return;
            }
            try {
                $this->advance($run, $left);
            } catch (\Throwable $e) {
                // one website must not stop the runs of the others
                $this->logger->error('Feinwerk Retroactive Goals: run {id} stopped: {exception}', ['id' => $run->id, 'exception' => $e]);
            }
        }
    }

    /**
     * @return array{start_date: string|null, end_date: string|null}
     */
    public function getAvailablePeriod(int $idSite): array
    {
        $days = new SiteDays(Site::getTimezoneFor($idSite));
        $earliest = $this->period->getEarliestDay($idSite, $days);
        return ['start_date' => $earliest, 'end_date' => $earliest === null ? null : $days->today()];
    }

    /**
     * @param string|null $earliest first day that can be processed again, in the run's time zone
     */
    public function canUndo(Run $run, ?string $earliest): bool
    {
        if (!in_array($run->status, self::UNDOABLE, true)) {
            return false;
        }
        $days = $run->summary->days();
        if (!$days) {
            return $run->status !== Run::DONE;
        }
        return $earliest !== null && end($days) >= $earliest;
    }

    public function deletePreview(Run $run): void
    {
        if (!$this->runs->delete($run, [Run::PREVIEW, Run::PREVIEWED])) {
            $this->refresh($run);
            throw self::wrongStatus($run, "only previews ('preview', 'previewed') can be discarded.");
        }
    }

    public function deleteOldPreviews(): void
    {
        $limit = Date::now()->subDay(self::DAYS_KEEP_PREVIEWS)->getDatetime();
        foreach ($this->runs->findByStatus([Run::PREVIEW, Run::PREVIEWED]) as $run) {
            if ($run->created < $limit) {
                $this->runs->delete($run, [Run::PREVIEW, Run::PREVIEWED]);
            }
        }
    }

    /**
     * One step. Conversions, the plugin's records and the position in the visits change together or not at all.
     *
     * The run is read again before every step: meanwhile somebody may have undone or discarded it.
     *
     * The database takes back a step that gets in the way of the tracker: after a deadlock, and newer MariaDB servers also
     * when a visit goes on between reading and locking it. Nothing of it is stored then, so it is simply repeated.
     *
     * @param bool $namesVisits false: the plugin with the fast copy could not be told, it has to look at whole days after this run
     * @return bool false if the work cannot go on, because of an error or because the run is gone
     */
    private function tryStep(Run $run, SiteDays $days, ?string $earliest, int $repeats = self::REPEATS, bool $namesVisits = true): bool
    {
        $start = microtime(true);
        if (!$this->refresh($run)) {
            return false;
        }
        if (!self::hasWork($run)) {
            return true;
        }
        $status = $run->status;
        $lastError = $run->error;
        // the recalculation can create archive tables, which ends a transaction, and may be repeated without harm
        $db = in_array($status, [Run::ADDING, Run::UNDOING], true) ? Db::get() : null;
        if ($db) {
            $db->beginTransaction();
        }
        try {
            // from here on an undo waits until the step is stored
            if ($db && (!$this->refresh($run, true) || $run->status !== $status)) {
                $db->rollBack();
                return true;
            }
            $run->error = null;
            $run->namesVisits = $run->namesVisits && $namesVisits;
            $idVisits = $this->step($run, $days, $earliest);
            $saved = $this->runs->save($run, $status);
            if ($db) {
                if ($run->namesVisits && !$this->changedVisits->tell($run->idSite, $idVisits)) {
                    self::rollBack($db);
                    return $this->tryStep($run, $days, $earliest, $repeats, false);
                }
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($db) {
                self::rollBack($db);
                if ($repeats > 0 && !$e instanceof BadRequest && microtime(true) - $start < self::SECONDS_TO_REPEAT) {
                    return $this->tryStep($run, $days, $earliest, $repeats - 1, $namesVisits);
                }
            }
            $error = ($e instanceof BadRequest ? '' : Run::INTERNAL_ERROR) . $e->getMessage();
            $this->runs->change($run, [$status], ['error' => $error]);
            $this->refresh($run);
            if ($lastError !== $error) { // the hourly task tries it again and again
                $this->logger->error('Feinwerk Retroactive Goals: run {id} stopped: {exception}', ['id' => $run->id, 'exception' => $e]);
            }
            return false;
        }
        if (!$saved) {
            return $this->refresh($run); // somebody has decided otherwise during this step
        }
        if (in_array($run->status, [Run::DONE, Run::UNDONE], true)) {
            $this->tellOthers($run);
        }
        return true;
    }

    /** @param \Zend_Db_Adapter_Abstract|\Piwik\Db\AdapterInterface $db */
    private static function rollBack($db): void
    {
        try {
            $db->rollBack();
        } catch (\Throwable $e) {
            // the database has already taken everything back, for example after a deadlock
        }
    }

    /**
     * Reads the current state into the given run.
     */
    private function refresh(Run $run, bool $lock = false): bool
    {
        $current = $this->runs->find($run->idSite, $run->id, $lock);
        if ($current === null) {
            return false;
        }
        foreach (get_object_vars($current) as $field => $value) {
            $run->$field = $value;
        }
        return true;
    }

    private function tellOthers(Run $run): void
    {
        try {
            /**
             * Triggered after conversions of the past were added to a goal or removed again and Matomo has been asked to
             * process the reports of these days again. For plugins that keep numbers of past conversions.
             *
             * @param int $idSite ID of the website.
             * @param int $idGoal ID of the goal.
             * @param string $startDate First day of the calculated period, YYYY-MM-DD in the website's time zone.
             * @param string $endDate Last day of the calculated period.
             * @param string $change `added` or `undone`.
             * @param bool $namesVisits False if Feinwerk Data Engine could not be told of each changed visit during the run:
             *                          then any visit of these days can have changed.
             */
            Piwik::postEvent('FeinwerkRetroactiveGoals.conversionsChanged', [
                $run->idSite,
                $run->idGoal,
                $run->dateFrom,
                $run->dateTo,
                $run->status === Run::DONE ? 'added' : 'undone',
                $run->namesVisits,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Feinwerk Retroactive Goals: another plugin failed after run {id}: {exception}', ['id' => $run->id, 'exception' => $e]);
        }
    }

    /**
     * Turns a finished preview into the task to add its conversions.
     */
    public function addConversions(Run $run): void
    {
        $allowed = "conversions can only be added after a finished preview ('previewed').";
        if ($run->status !== Run::PREVIEWED) {
            throw self::wrongStatus($run, $allowed);
        }
        if (!self::isGoalUnchanged($run)) {
            throw new BadRequest("idRun: the goal {$run->idGoal} was changed since the preview or deleted, please start a new preview.");
        }
        if ($run->timezone !== Site::getTimezoneFor($run->idSite)) {
            throw new BadRequest('idRun: the website has another time zone since the preview, please start a new preview.');
        }
        $earliest = $this->earliestDay($run);
        if ($earliest === null || $run->dateFrom < $earliest) {
            throw new BadRequest('idRun: Matomo has deleted raw data since the preview, please start a new preview.');
        }

        $run->status = Run::ADDING;
        $run->added = Date::now()->getDatetime();
        $run->cursorTime = $run->lastActionBefore();
        $run->cursorIdVisit = 0;
        $run->visitsChecked = 0;
        $run->summary = new Summary();
        $run->error = null;
        $run->namesVisits = true; // only from here on visits change
        if (!$this->runs->save($run, Run::PREVIEWED)) {
            $this->refresh($run);
            throw self::wrongStatus($run, $allowed);
        }
    }

    /**
     * Turns a run with added conversions, also an unfinished one, into the task to remove them.
     */
    public function undo(Run $run): void
    {
        $allowed = 'only a run that has added conversions can be undone.';
        if (!in_array($run->status, self::UNDOABLE, true)) {
            throw self::wrongStatus($run, $allowed);
        }
        $this->guard->forget();
        if (!$this->canUndo($run, $this->earliestDay($run)) || !$this->canProcessAnyDayAgain($run)) {
            throw new BadRequest("idRun: the run {$run->id} added no conversions, or Matomo has deleted data of its days since and cannot process their reports again.");
        }

        // a step of the work may end right now: the rest of the run stays as that step stores it
        $changed = $this->runs->change($run, self::UNDOABLE, [
            'status' => Run::UNDOING,
            'ts_undone' => Date::now()->getDatetime(),
            'cursor_time' => self::BEFORE_ALL_DAYS,
            'error' => null,
        ]);
        $this->refresh($run);
        if (!$changed) {
            throw self::wrongStatus($run, $allowed);
        }
    }

    /**
     * The thorough part of the question whether a run can be undone. It counts visits, so a list of runs does without it.
     */
    public function canProcessAnyDayAgain(Run $run): bool
    {
        $days = new SiteDays($run->timezone);
        $earliest = $this->period->getEarliestDay($run->idSite, $days);
        foreach ($run->summary->days() as $day) {
            if ($this->canProcessAgain($run, $day, $days, $earliest)) {
                return true;
            }
        }
        return $run->summary->days() === [];
    }

    private static function isGoalUnchanged(Run $run): bool
    {
        $goal = GoalsAPI::getInstance()->getGoal($run->idSite, $run->idGoal);

        return !empty($goal) && $run->goal->countsLike(GoalDefinition::fromMatomo($goal));
    }

    private static function wrongStatus(Run $run, string $allowed): BadRequest
    {
        return new BadRequest("idRun: the run {$run->id} has the status '{$run->status}', $allowed");
    }

    private static function hasWork(Run $run): bool
    {
        return in_array($run->status, Run::WORKING, true);
    }

    /** @return int[] visits that got conversions or lost them */
    private function step(Run $run, SiteDays $days, ?string $earliest): array
    {
        switch ($run->status) {
            case Run::ADDING:
                if (!self::isGoalUnchanged($run)) {
                    throw new BadRequest('the goal was changed or deleted while its conversions were being added. Please undo this run.');
                }
                // no break, both search
            case Run::PREVIEW:
                return $this->search($run, $days, $earliest);
            case Run::UNDOING:
                return $this->remove($run, $days, $earliest);
            case Run::RECALCULATING:
            case Run::RECALCULATING_UNDO:
                $this->recalculate($run, $days, $earliest);
        }
        return [];
    }

    /** @return int[] visits that got conversions */
    private function search(Run $run, SiteDays $days, ?string $earliest): array
    {
        $block = $this->scanner->next($run);
        $hits = $this->onProtectedDays($run, $block->hits, $days, $earliest);
        $idVisits = [];

        if ($run->status === Run::PREVIEW) {
            $converted = $hits ? $this->logs->getConvertedFlags(array_keys($hits)) : [];
            $newlyConverted = array_map(static function (int $idVisit) use ($converted): bool {
                return empty($converted[$idVisit]);
            }, array_combine(array_keys($hits), array_keys($hits)));
        } else {
            [$hits, $newlyConverted] = $hits ? $this->writer->add($run, $hits) : [[], []];
            $idVisits = array_keys($hits);
        }
        $this->sumUp($run, $hits, $newlyConverted, $days);

        $run->visitsChecked += $block->visitsChecked;
        $run->cursorTime = $block->cursorTime;
        $run->cursorIdVisit = $block->cursorIdVisit;
        if ($block->isLast) {
            if ($run->status === Run::PREVIEW) {
                $run->status = Run::PREVIEWED;
            } else {
                $this->startRecalculation($run, Run::RECALCULATING);
            }
        }
        return $idVisits;
    }

    /**
     * Leaves out days whose reports must not be processed again, and notes them.
     *
     * @param array<int, Hit[]> $hitsByVisit
     * @return array<int, Hit[]>
     */
    private function onProtectedDays(Run $run, array $hitsByVisit, SiteDays $days, ?string $earliest): array
    {
        $kept = [];
        foreach ($hitsByVisit as $idVisit => $hits) {
            foreach ($hits as $hit) {
                $day = $days->dayOf($hit->serverTime);
                if ($this->canProcessAgain($run, $day, $days, $earliest)) {
                    $kept[$idVisit][] = $hit;
                } else {
                    $run->summary->skip($day);
                }
            }
        }
        return $kept;
    }

    private function canProcessAgain(Run $run, string $day, SiteDays $days, ?string $earliest): bool
    {
        return $earliest !== null && $day >= $earliest && $this->guard->canProcessAgain($run->idSite, $day, $days);
    }

    /**
     * @param array<int, Hit[]> $hitsByVisit
     * @param array<int, bool> $newlyConverted
     */
    private function sumUp(Run $run, array $hitsByVisit, array $newlyConverted, SiteDays $days): void
    {
        foreach ($hitsByVisit as $idVisit => $hits) {
            foreach ($hits as $i => $hit) {
                $isFirst = $i === 0;
                $run->summary->add(
                    $days->dayOf($hit->serverTime),
                    1,
                    $isFirst ? 1 : 0,
                    $isFirst && $newlyConverted[$idVisit] ? 1 : 0,
                    $hit->revenue
                );
                $run->summary->addExample($idVisit, $hit->idLinkVa, $hit->revenue);
            }
        }
    }

    /**
     * Removes conversions day by day. Those on days whose reports cannot be processed again stay: the reports would still
     * count them.
     *
     * @return int[] visits that lost conversions, one of them can come several times
     */
    private function remove(Run $run, SiteDays $days, ?string $earliest): array
    {
        $idVisits = [];
        foreach (self::daysLeft($run) as $day) {
            if ($this->canProcessAgain($run, $day, $days, $earliest)) {
                $left = Scanner::VISITS_PER_BLOCK - count($idVisits);
                $idVisits = array_merge($idVisits, $this->writer->remove($run, $days->startOf($day), $days->endOf($day), $left));
                if (count($idVisits) >= Scanner::VISITS_PER_BLOCK) {
                    return $idVisits; // there may be more on this day
                }
            } else {
                $run->summary->keep($day);
            }
            $run->cursorTime = $day . ' 00:00:00';
        }
        $this->startRecalculation($run, Run::RECALCULATING_UNDO);
        return $idVisits;
    }

    private function startRecalculation(Run $run, string $status): void
    {
        $run->status = $status;
        $run->cursorTime = self::BEFORE_ALL_DAYS;
    }

    private function recalculate(Run $run, SiteDays $days, ?string $earliest): void
    {
        $left = self::daysLeft($run);
        $next = array_slice($left, 0, self::DAYS_PER_STEP);
        $possible = [];
        foreach ($next as $day) {
            if ($this->canProcessAgain($run, $day, $days, $earliest)) {
                $possible[] = $day;
            } elseif ($run->status === Run::RECALCULATING) {
                $run->summary->skipAdded($day);
            } else {
                $run->summary->keep($day);
            }
        }
        if ($run->timezone !== Site::getTimezoneFor($run->idSite)) {
            // reports made since the change may count these conversions on the day before or after
            foreach ($possible as $day) {
                foreach ([SiteDays::previous($day), SiteDays::next($day)] as $other) {
                    if ($other <= $days->today() && $this->canProcessAgain($run, $other, $days, $earliest)) {
                        $possible[] = $other;
                    }
                }
            }
            $possible = array_values(array_unique($possible));
            sort($possible);
        }
        if ($next && !$run->namesVisits) {
            $this->changedVisits->tellDays($run->idSite, $next[0], end($next));
        }
        $this->recalculation->request($run->idSite, $possible);
        if ($next) {
            $run->cursorTime = end($next) . ' 00:00:00';
        }
        if (count($next) === count($left)) {
            $run->status = $run->status === Run::RECALCULATING ? Run::DONE : Run::UNDONE;
        }
    }

    /**
     * @return int|null days still to work on while conversions are removed or reports processed again, else null
     */
    public function countDaysLeft(Run $run): ?int
    {
        $byDay = [Run::UNDOING, Run::RECALCULATING, Run::RECALCULATING_UNDO];

        return in_array($run->status, $byDay, true) ? count(self::daysLeft($run)) : null;
    }

    /**
     * @return string[] days with conversions after the one handled last
     */
    private static function daysLeft(Run $run): array
    {
        $done = substr($run->cursorTime, 0, 10);

        return array_values(array_filter($run->summary->days(), static function (string $day) use ($done): bool {
            return $day > $done;
        }));
    }

    /** The first day whose reports can be processed again, in the time zone of the run. */
    public function earliestDay(Run $run): ?string
    {
        return $this->period->getEarliestDay($run->idSite, new SiteDays($run->timezone));
    }

    private static function checkPeriod(string $from, string $to, string $earliest, string $today): void
    {
        foreach (['startDate' => $from, 'endDate' => $to] as $name => $day) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
            if (!$parsed || $parsed->format('Y-m-d') !== $day) {
                throw new BadRequest("$name: '$day' is no date in the form YYYY-MM-DD.");
            }
            if ($day < $earliest || $day > $today) {
                throw new BadRequest("$name: $day is outside the days that can be calculated for this website, $earliest to $today.");
            }
        }
        if ($from > $to) {
            throw new BadRequest("startDate: $from is after endDate $to.");
        }
        if ((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days >= self::MAX_DAYS) {
            throw new BadRequest('startDate: a run covers at most ' . self::MAX_DAYS . ' days, please split the period.');
        }
    }
}
