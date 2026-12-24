<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Fast;

use Piwik\Cache;
use Piwik\Common;
use Piwik\Date;
use Piwik\Log\LoggerInterface;
use Piwik\Plugins\FeinwerkDataEngine\DataEngine;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\LogReader;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\PatternMatcher;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\VisitMatcher;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\Run;
use Piwik\SettingsServer;

/**
 * Names the visits a preview has to look at, where Matomo has the plugin Feinwerk Data Engine with a fast copy of the raw
 * data: those with an action of the period that matches the goal's pattern.
 *
 * The list only leaves out visits. What counts as a conversion is decided from Matomo's own tables as without the copy, so
 * a visit too many changes nothing. For the same reason conversions play no part here: those of the copy can be old.
 */
class Candidates
{
    /** visits asked for at once */
    private const VISITS = 20000;
    /** pages, titles or event names read at once: about 50 MB, and where PHP has little memory */
    private const NAMES = 100000;
    private const NAMES_WITH_LITTLE_MEMORY = 20000;
    private const LITTLE_MEMORY = 512;
    private const MAX_NAMES = 1000000;
    /** a goal with more matching pages is reached in most visits, or the question gets too long */
    private const MAX_MATCHES = 20000;
    /** for everything that is asked at once: somebody waits for the page */
    private const SECONDS = 20;
    /** actions that were being recorded when the copy was made */
    private const SECONDS_BEFORE_COPY = 300;
    /** visits this much older no longer go on, so Matomo and the copy have to know the same number of them */
    private const SECONDS_UNTIL_SETTLED = 3600;
    private const SECONDS_TO_REMEMBER = 3600;
    private const SECONDS_BEFORE_NEXT_TRY = 600;
    private const SECONDS_AFTER_BREAKDOWN = 86400;
    private const TABLES = ['log_visit', 'log_link_visit_action', 'log_action'];

    /** @var callable */
    private $open;
    /** @var string run the list belongs to */
    private $listFor = '';
    /** @var CandidateList|null */
    private $list;
    /** @var float */
    private $deadline = 0.0;

    /**
     * @param callable|null $open function (int $idSite, string $startUtc, string $endUtc): ?object, the copy as
     *                            DataEngine::source() returns it
     */
    public function __construct(
        private readonly LogReader $logs,
        private readonly PatternMatcher $pattern,
        private readonly LoggerInterface $logger,
        ?callable $open = null,
        private readonly int $visits = self::VISITS,
        private ?int $names = null
    ) {
        $this->open = $open ?? static function (int $idSite, string $startUtc, string $endUtc): ?object {
            return class_exists(DataEngine::class) ? DataEngine::source($idSite, $startUtc, $endUtc, self::TABLES) : null;
        };
        $megabytes = SettingsServer::getMemoryLimitValue();
        $this->names ??= $megabytes !== false && $megabytes < self::LITTLE_MEMORY ? self::NAMES_WITH_LITTLE_MEMORY : self::NAMES;
    }

    /**
     * @return CandidateList|null null: every visit has to be looked at
     */
    public function of(Run $run): ?CandidateList
    {
        $key = self::key($run);
        $cache = Cache::getLazyCache();
        if ($this->listFor !== $key) {
            $remembered = $cache->fetch($key);
            $this->listFor = $key;
            $this->list = is_array($remembered) && $remembered ? new CandidateList(...$remembered) : null;
            if ($remembered === []) {
                return null;
            }
        } elseif ($this->list === null) {
            return null;
        }
        if ($this->list !== null && ($this->list->isComplete || !$this->isAtEnd($run))) {
            return $this->list;
        }

        // if the process breaks off here, for example without memory, the next one must not do the same
        $cache->save($key, [], self::SECONDS_AFTER_BREAKDOWN);
        try {
            $found = $this->ask($run, $this->list);
        } catch (\Throwable $e) {
            // Matomo's own tables answer everything, only slower; a refusal of the copy is no error
            if (!isset(get_object_vars($e)['refusal'])) {
                $this->logger->warning('Feinwerk Retroactive Goals: the fast copy did not answer: {exception}', ['exception' => $e]);
            }
            $found = null;
        }
        $cache->save($key, $found ?? [], $found === null ? self::SECONDS_BEFORE_NEXT_TRY : self::SECONDS_TO_REMEMBER);

        return $this->list = $found === null ? null : new CandidateList(...$found);
    }

    /** The search is over, nobody needs the list any more. */
    public function forget(Run $run): void
    {
        Cache::getLazyCache()->delete(self::key($run));
    }

    private static function key(Run $run): string
    {
        return 'fwRetroactiveGoals.candidates.' . $run->id . '.' . strtotime($run->created);
    }

    private function isAtEnd(Run $run): bool
    {
        return $this->list->covers($run->cursorTime, $run->cursorIdVisit)
            && !$this->list->after($run->cursorTime, $run->cursorIdVisit, 1);
    }

    /**
     * @param CandidateList|null $before the list that is used up, null for the first one
     * @return array{string, array[], bool, int[]}|null what CandidateList is made of
     */
    private function ask(Run $run, ?CandidateList $before): ?array
    {
        $this->deadline = microtime(true) + self::SECONDS;
        if ($run->goal->isVisitDuration() || $this->pattern->matches($run->goal, '')) {
            return null; // no name decides, or actions without a page or name count, too
        }
        $end = min($run->cursorTime, Date::now()->getDatetime());
        if ($end <= $run->tsFrom) {
            return null;
        }
        $copy = ($this->open)($run->idSite, $run->tsFrom, $end);
        if ($copy === null) {
            return null;
        }
        $asOf = gmdate('Y-m-d H:i:s', $copy->asOf()->getTimestamp() - self::SECONDS_BEFORE_COPY);
        // the copy only knows the days it was asked for
        $afterEnd = Date::factory($end)->addPeriod(1, 'second')->getDatetime();
        $period = [$run->idSite, $run->tsFrom, min($run->tsTo, $afterEnd)];
        if (!$this->hasAllVisits($copy, $run, min($afterEnd, gmdate('Y-m-d H:i:s', strtotime($asOf . ' UTC') - self::SECONDS_UNTIL_SETTLED)))) {
            return null;
        }
        $idActions = $before ? $before->idActions : $this->matchingActions($copy, $run, $period);
        if ($idActions === null) {
            return null;
        }
        if (!$idActions) {
            return [$asOf, [], true, []];
        }

        $visits = $this->rows(
            $copy,
            'SELECT v.idvisit, v.visit_last_action_time FROM ' . Common::prefixTable('log_visit') . ' v
              WHERE v.idsite = ? AND v.visit_last_action_time >= ? AND v.visit_last_action_time < ?
                AND NOT (v.visit_last_action_time = ? AND v.idvisit >= ?)
                AND v.idvisit IN (
                    SELECT l.idvisit FROM ' . Common::prefixTable('log_link_visit_action') . ' l
                     WHERE l.idsite = ? AND l.server_time >= ? AND l.server_time < ?
                       AND l.' . VisitMatcher::columnToMatch($run->goal) . ' IN (' . implode(',', array_fill(0, count($idActions), '?')) . ')
                )
              ORDER BY v.visit_last_action_time DESC, v.idvisit DESC
              LIMIT ' . $this->visits,
            array_merge([$run->idSite, $run->tsFrom, min($afterEnd, $asOf), $run->cursorTime, $run->cursorIdVisit], $period, $idActions)
        );
        if ($visits === null) {
            return null;
        }
        $isComplete = count($visits) < $this->visits;
        if (!$before && !$isComplete && $this->isHardlyLess($run, $end, $visits)) {
            return null;
        }
        return [$asOf, $visits, $isComplete, $idActions];
    }

    /** Visits that were imported later with an earlier time can be missing in the copy for some hours. */
    private function hasAllVisits(object $copy, Run $run, string $until): bool
    {
        if ($until <= $run->tsFrom) {
            return true;
        }
        $rows = $this->rows(
            $copy,
            'SELECT COUNT(*) AS visits FROM ' . Common::prefixTable('log_visit') . '
              WHERE idsite = ? AND visit_last_action_time >= ? AND visit_last_action_time < ?',
            [$run->idSite, $run->tsFrom, $until]
        );
        return $rows !== null && (int) $rows[0]['visits'] >= $this->logs->countVisits($run->idSite, $run->tsFrom, $until);
    }

    /** Whether nearly every visit is a candidate: then the question costs more than it saves. */
    private function isHardlyLess(Run $run, string $end, array $candidates): bool
    {
        $last = end($candidates)['visit_last_action_time'];

        return $this->logs->countVisits($run->idSite, $last, $end) < 2 * count($candidates);
    }

    /**
     * @param array $period website, first moment and first moment after the end
     * @return int[]|null IDs of the pages, titles or names in the period that match, null if there are too many or no time is left
     */
    private function matchingActions(object $copy, Run $run, array $period): ?array
    {
        $column = VisitMatcher::columnToMatch($run->goal);
        $likes = NameFilter::patterns($run->goal->patternType, $run->goal->pattern);
        $filter = $likes ? 'AND (' . implode(' OR ', array_fill(0, count($likes), 'a.name LIKE ?')) . ')' : '';
        $matching = [];
        $last = 0;
        for ($read = 0; $read < self::MAX_NAMES; $read += $this->names) {
            $rows = null; // the names before need not stay in memory while the next ones come
            $rows = $this->rows(
                $copy,
                'SELECT a.idaction, a.name, a.url_prefix FROM ' . Common::prefixTable('log_action') . ' a
                  WHERE a.idaction > ? ' . $filter . ' AND a.idaction IN (
                        SELECT DISTINCT l.' . $column . ' FROM ' . Common::prefixTable('log_link_visit_action') . ' l
                         WHERE l.idsite = ? AND l.server_time >= ? AND l.server_time < ?
                  )
                  ORDER BY a.idaction LIMIT ' . $this->names,
                array_merge([$last], $likes, $period)
            );
            if ($rows === null) {
                return null;
            }
            foreach ($rows as $row) {
                $last = (int) $row['idaction'];
                if ($this->pattern->matches($run->goal, LogReader::completeName($row))) {
                    $matching[] = $last;
                }
            }
            if (count($matching) > self::MAX_MATCHES) {
                return null;
            }
            if (count($rows) < $this->names) {
                return $matching;
            }
        }
        return null;
    }

    /**
     * @return array[]|null null when no time is left
     */
    private function rows(object $copy, string $sql, array $bind): ?array
    {
        $seconds = (int) floor($this->deadline - microtime(true));

        return $seconds < 1 ? null : $copy->fetchAll($copy->sql($sql), $bind, $seconds);
    }
}
