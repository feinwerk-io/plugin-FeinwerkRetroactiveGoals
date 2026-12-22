<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Period;

use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\LogReader;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\ReportReader;
use Piwik\SettingsPiwik;
use Piwik\Site;

/**
 * Finds days whose reports must not be processed again, because Matomo would replace them with lower numbers.
 *
 * Processing a day again also processes its week, month and year again. Matomo adds those up from the reports of the
 * days, weeks and months in them and counts their unique visitors from the raw data. So everything they are made of must
 * still be there, not only the raw data of the day itself.
 */
class DayGuard
{
    /** visits deleted one by one, for example on a privacy request, may be missing */
    private const TOLERANCE = 0.05;

    /** @var LogReader */
    private $logs;
    /** @var ReportReader */
    private $reports;
    /** @var array<string, bool> results of earlier checks */
    private $checked = [];
    /** @var array<string, array> reports by website, kind of period and month */
    private $reportsOfMonth = [];
    /** @var array<string, int> visits in the raw data by website, time zone and period, see countVisits() */
    private $visits = [];

    public function __construct(LogReader $logs, ReportReader $reports)
    {
        $this->logs = $logs;
        $this->reports = $reports;
    }

    /** The raw data changes while a console run is on its way. */
    public function forget(): void
    {
        $this->checked = $this->reportsOfMonth = $this->visits = [];
    }

    /**
     * Whether the raw data still has the visits the day's report knows.
     */
    public function isComplete(int $idSite, string $day, SiteDays $days): bool
    {
        $reported = $this->reportsOf($idSite, ReportReader::DAY, substr($day, 0, 7))[$day]['visits'] ?? 0;

        return !$reported || $this->countVisits($idSite, $day, $day, $days) >= $reported * (1 - self::TOLERANCE);
    }

    /**
     * Whether the reports of the day, its week, month and year keep their numbers when Matomo processes them again.
     */
    public function canProcessAgain(int $idSite, string $day, SiteDays $days): bool
    {
        $monday = self::move($day, 'monday this week');
        $month = substr($day, 0, 7);
        $year = substr($day, 0, 4);

        return $this->isWeekIntact($idSite, $monday, $days)
            && $this->isMonthIntact($idSite, $month, $days)
            // Matomo processes the current year again anyway
            && ($year === substr($days->today(), 0, 4) || $this->isYearIntact($idSite, $year, $days));
    }

    private function isWeekIntact(int $idSite, string $monday, SiteDays $days): bool
    {
        return $this->remember("$idSite {$days->timezone()} week $monday", function () use ($idSite, $monday, $days): bool {
            $visits = 0;
            for ($day = $monday, $i = 0; $i < 7; $i++, $day = SiteDays::next($day)) {
                $visits += $this->reportsOf($idSite, ReportReader::DAY, substr($day, 0, 7))[$day]['visits'] ?? 0;
                if (!$this->isComplete($idSite, $day, $days) || $this->isEmptied($idSite, ReportReader::DAY, $day, $day, $days)) {
                    return false;
                }
            }
            return $this->addsUp($idSite, ReportReader::WEEK, $monday, $visits);
        });
    }

    private function isMonthIntact(int $idSite, string $month, SiteDays $days): bool
    {
        return $this->remember("$idSite {$days->timezone()} month $month", function () use ($idSite, $month, $days): bool {
            $reports = $this->reportsOf($idSite, ReportReader::DAY, $month);
            if (!$this->addsUp($idSite, ReportReader::MONTH, "$month-01", array_sum(array_column($reports, 'visits')))) {
                return false;
            }
            foreach (array_keys($reports) as $day) {
                if (!$this->isComplete($idSite, $day, $days) || $this->isEmptied($idSite, ReportReader::DAY, $day, $day, $days)) {
                    return false;
                }
            }
            // Matomo takes the whole weeks of a month from their reports, the rest from those of the days
            foreach (array_keys($this->reportsOf($idSite, ReportReader::WEEK, $month)) as $monday) {
                if ($this->isEmptied($idSite, ReportReader::WEEK, $monday, self::move($monday, '+6 days'), $days)) {
                    return false;
                }
            }
            return true;
        });
    }

    private function isYearIntact(int $idSite, string $year, SiteDays $days): bool
    {
        return $this->remember("$idSite {$days->timezone()} year $year", function () use ($idSite, $year, $days): bool {
            $countsVisitors = SettingsPiwik::isUniqueVisitorsEnabled('year');
            $visits = 0;
            for ($i = 1; $i <= 12; $i++) {
                $month = sprintf('%s-%02d', $year, $i);
                $visits += $this->reportsOf($idSite, ReportReader::MONTH, $month)["$month-01"]['visits'] ?? 0;
                if ($this->isEmptied($idSite, ReportReader::MONTH, "$month-01", self::move("$month-01", 'last day of this month'), $days)) {
                    return false;
                }
                foreach ($countsVisitors ? array_keys($this->reportsOf($idSite, ReportReader::DAY, $month)) : [] as $day) {
                    if (!$this->isComplete($idSite, $day, $days)) {
                        return false;
                    }
                }
            }
            return $this->addsUp($idSite, ReportReader::YEAR, "$year-01-01", $visits);
        });
    }

    /**
     * Whether the reports a week, month or year is made of still know the visits it shows. Matomo can delete even these
     * numbers. An outdated report proves nothing, Matomo replaces it anyway.
     */
    private function addsUp(int $idSite, int $period, string $firstDay, int $visits): bool
    {
        $report = $this->reportsOf($idSite, $period, substr($firstDay, 0, 7))[$firstDay] ?? null;

        return $report === null || $report['is_outdated'] || $visits >= $report['visits'] * (1 - self::TOLERANCE);
    }

    /**
     * Whether Matomo has deleted the content of a report but still takes it for finished: it would count as empty.
     */
    private function isEmptied(int $idSite, int $period, string $from, string $to, SiteDays $days): bool
    {
        $report = $this->reportsOf($idSite, $period, substr($from, 0, 7))[$from] ?? null;

        return $report !== null && $report['has_no_content'] && ($report['visits'] || $this->countVisits($idSite, $from, $to, $days));
    }

    private function reportsOf(int $idSite, int $period, string $month): array
    {
        $key = "$idSite $period $month";
        return $this->reportsOfMonth[$key] = $this->reportsOfMonth[$key] ?? $this->reports->getReports($idSite, $period, $month);
    }

    private function countVisits(int $idSite, string $from, string $to, SiteDays $days): int
    {
        $key = "$idSite {$days->timezone()} $from $to";
        if (!isset($this->visits[$key])) {
            $counts = [];
            // if the website got another time zone since the run began, its reports are partly made of other days
            foreach ([$days, new SiteDays(Site::getTimezoneFor($idSite))] as $zone) {
                $start = $zone->startOf($from);
                $end = $zone->endOf($to);
                $counts["$start $end"] = $counts["$start $end"] ?? $this->logs->countVisits($idSite, $start, $end);
            }
            $this->visits[$key] = max($counts);
        }
        return $this->visits[$key];
    }

    private function remember(string $key, callable $check): bool
    {
        return $this->checked[$key] = $this->checked[$key] ?? $check();
    }

    private static function move(string $day, string $by): string
    {
        return (new \DateTimeImmutable($day, new \DateTimeZone('UTC')))->modify($by)->format('Y-m-d');
    }
}
