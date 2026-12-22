<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Run;

use Piwik\Access;
use Piwik\ArchiveProcessor\Rules;
use Piwik\Date;
use Piwik\Log\LoggerInterface;
use Piwik\Option;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\LogReader;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\ReportReader;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\RunRepository;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Period\AvailablePeriod;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Period\SiteDays;
use Piwik\Plugins\SegmentEditor\Model as SegmentModel;
use Piwik\Segment;
use Piwik\Segment\SegmentExpression;
use Piwik\SettingsPiwik;
use Piwik\Site;

/**
 * Processes the reports of a run's days again if Matomo is going to delete the raw data they are made of.
 *
 * Otherwise Matomo does it only when a cron job or somebody who opens them asks for it. If that happens after the
 * deletion, Matomo replaces good reports with empty ones. It begins right after the run and not only when the deletion is
 * near: until then the plugin may be gone.
 */
class DueReports
{
    /** where the last round stopped, and when errors were logged */
    public const OPTION = 'fwRetroactiveGoals_DueReport';
    private const DAY = 86400;
    /** Matomo keeps numbers of its own for these visits, in 5.0.0 only for the first two */
    private const VISITOR_SEGMENTS = [
        'Piwik\Plugins\VisitFrequency\API::NEW_VISITOR_SEGMENT',
        'Piwik\Plugins\VisitFrequency\API::RETURNING_VISITOR_SEGMENT',
        'Piwik\Plugins\AIAgents\API::AI_AGENT_SEGMENT',
        'Piwik\Plugins\AIAgents\API::HUMAN_SEGMENT',
    ];
    private const NAMES = [
        ReportReader::DAY => 'day',
        ReportReader::WEEK => 'week',
        ReportReader::MONTH => 'month',
        ReportReader::YEAR => 'year',
    ];

    /** @var RunRepository */
    private $runs;
    /** @var LogReader */
    private $logs;
    /** @var ReportReader */
    private $reports;
    /** @var AvailablePeriod */
    private $period;
    /** @var Recalculation */
    private $recalculation;
    /** @var SegmentModel */
    private $segments;
    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        RunRepository $runs,
        LogReader $logs,
        ReportReader $reports,
        AvailablePeriod $period,
        Recalculation $recalculation,
        SegmentModel $segments,
        LoggerInterface $logger
    ) {
        $this->runs = $runs;
        $this->logs = $logs;
        $this->reports = $reports;
        $this->period = $period;
        $this->recalculation = $recalculation;
        $this->segments = $segments;
        $this->logger = $logger;
    }

    /** Processes at least one report. */
    public function process(float $seconds): void
    {
        if ($this->period->firstDayKept() === null) {
            return; // nothing is deleted
        }
        $state = (array) json_decode((string) Option::get(self::OPTION), true) + ['report' => '', 'started' => 0, 'is_open' => false, 'logged' => 0];
        if ($state['is_open'] && $state['started'] > Date::now()->getTimestamp() - self::DAY) {
            return; // a report that ends the whole request must not keep Matomo's other tasks from their work every hour
        }
        Access::doAsSuperUser(function () use ($state, $seconds) {
            $this->processAll(self::startAfter($this->find(), $state['report']), $state, microtime(true) + $seconds);
        });
    }

    private function processAll(array $due, array $state, float $end): void
    {
        $hasFailed = false;
        $left = count($due);
        foreach ($due as $key => $report) {
            self::remember(['report' => $key, 'is_open' => true] + $state);
            try {
                foreach ($report['segments'] as $doneFlag => $segment) {
                    $this->recalculation->processNow($report['idsite'], $report['period'], self::NAMES[$report['period']], $report['date'], $doneFlag, $segment);
                }
            } catch (\Throwable $e) {
                $hasFailed = true;
                if ($state['logged'] <= Date::now()->getTimestamp() - self::DAY) { // the hourly task tries it again and again
                    $this->logger->error('Feinwerk Retroactive Goals: the report {report} could not be processed: {exception}', ['report' => $key, 'exception' => $e]);
                    $state['logged'] = Date::now()->getTimestamp();
                }
            }
            $left--;
            if (microtime(true) >= $end) {
                break;
            }
        }
        if ($left || $hasFailed) {
            self::remember(['report' => $left ? $key : '', 'is_open' => false] + $state);
        } else {
            Option::delete(self::OPTION);
        }
    }

    private static function remember(array $state): void
    {
        Option::set(self::OPTION, (string) json_encode(['started' => Date::now()->getTimestamp()] + $state));
    }

    /** Goes on where the last round stopped, so that a report that never comes to an end does not hold up the others. */
    private static function startAfter(array $due, string $last): array
    {
        $next = array_filter($due, static function (string $key) use ($last): bool {
            return strcmp($key, $last) > 0;
        }, ARRAY_FILTER_USE_KEY);

        return $next + $due;
    }

    /**
     * All outdated reports, whether or not Matomo still has all their raw data: nobody gets the old numbers back, and
     * later there is only less of it.
     *
     * @return array<string, array{idsite: int, period: int, date: string, segments: array<string, string>}> month by
     *         month, the earliest first, and in each the days before the weeks and the month that are made of them
     */
    private function find(): array
    {
        $due = [];
        foreach ($this->changedDays() as $idSite => $changedDays) {
            $oldestVisit = $this->logs->getOldestVisitTime($idSite);
            if ($oldestVisit === null) {
                continue;
            }
            $days = new SiteDays(Site::getTimezoneFor($idSite));
            $oldestDay = $days->dayOf($oldestVisit);
            $segments = null;
            $outdated = [];
            foreach (array_keys($changedDays) as $day) {
                foreach ($day < $oldestDay ? [] : self::periodsOf($day) as $period => [$from, $to]) {
                    $month = substr($from, 0, 7);
                    // a year only after all of its months
                    $key = ($period === ReportReader::YEAR ? substr($to, 0, 7) : $month) . " $period $from $idSite";
                    if (isset($due[$key]) || $to >= $days->today()) {
                        continue; // Matomo processes running periods again on its own
                    }
                    $outdated["$period $month"] = $outdated["$period $month"] ?? $this->reports->getOutdated($idSite, $period, $month);
                    if (empty($outdated["$period $month"][$from])) {
                        continue;
                    }
                    $segments = $segments ?? $this->segmentsOf($idSite);
                    $found = self::withSegments($outdated["$period $month"][$from], $segments);
                    if ($found) {
                        $due[$key] = ['idsite' => $idSite, 'period' => $period, 'date' => $from, 'segments' => $found];
                    }
                }
            }
        }
        ksort($due, SORT_STRING);
        return $due;
    }

    /**
     * @return array<string, string> the definition of the segment by the name of the report, in the order of the segments
     */
    private static function withSegments(array $doneFlags, array $segments): array
    {
        $found = [];
        foreach ($segments as $hash => $definition) {
            foreach ($doneFlags as $doneFlag) {
                if (explode('.', $doneFlag)[0] === "done$hash") {
                    $found[$doneFlag] = $definition;
                }
            }
        }
        return $found;
    }

    /**
     * @return array<int, array<string, bool>> by website and day
     */
    private function changedDays(): array
    {
        $changed = [];
        foreach ($this->runs->findByStatus([Run::RECALCULATING, Run::DONE, Run::RECALCULATING_UNDO, Run::UNDONE]) as $run) {
            foreach ($run->summary->days() as $day) {
                // with another time zone since the run, the days before and after were processed again too
                foreach ([SiteDays::previous($day), $day, SiteDays::next($day)] as $changedDay) {
                    $changed[$run->idSite][$changedDay] = true;
                }
            }
        }
        return $changed;
    }

    /**
     * @return array<int, string[]> first and last day of the periods a day belongs to
     */
    private static function periodsOf(string $day): array
    {
        $date = new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
        $periods = [
            ReportReader::DAY => [$day, $day],
            ReportReader::WEEK => [$date->modify('monday this week')->format('Y-m-d'), $date->modify('sunday this week')->format('Y-m-d')],
            ReportReader::MONTH => [$date->format('Y-m-01'), $date->format('Y-m-t')],
        ];
        if (SettingsPiwik::isUniqueVisitorsEnabled('year')) { // otherwise a year needs only the reports of its months
            $periods[ReportReader::YEAR] = [$date->format('Y-01-01'), $date->format('Y-12-31')];
        }
        return $periods;
    }

    /**
     * @return array<string, string> definitions by the hash Matomo stores with their reports; '' stands for all visits.
     *         Those for kinds of visitors come last: Matomo usually processes them with the others. Without those that
     *         only the cron job processes; it leaves out segments that Matomo processes when somebody opens them.
     */
    private function segmentsOf(int $idSite): array
    {
        $definitions = array_merge([''], array_column($this->segments->getAllSegmentsForAllUsers($idSite), 'definition'));
        foreach (array_filter(self::VISITOR_SEGMENTS, 'defined') as $visitors) {
            foreach ($definitions as $definition) {
                $combined[] = Segment::combine($definition, SegmentExpression::AND_DELIMITER, constant($visitors));
            }
        }
        $segments = [];
        foreach (array_merge($definitions, $combined ?? []) as $definition) {
            try {
                $segment = new Segment($definition, [$idSite]);
                if (Rules::isArchivingEnabledFor([$idSite], $segment, 'day')) {
                    $segments += [$segment->getHash() => $definition];
                }
            } catch (\Throwable $e) {
                continue; // it uses something that is gone, Matomo cannot process it either
            }
        }
        return $segments;
    }
}
