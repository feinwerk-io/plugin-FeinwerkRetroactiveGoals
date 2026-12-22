<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Period;

use Piwik\Date;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\LogReader;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\ReportReader;
use Piwik\Plugins\PrivacyManager\PrivacyManager;

/**
 * Which days of a website can be calculated.
 */
class AvailablePeriod
{
    /** time to process the reports of a run again before Matomo deletes the raw data */
    private const DAYS_BEFORE_DELETION = 3;

    /** @var LogReader */
    private $logs;
    /** @var ReportReader */
    private $reports;
    /** @var DayGuard */
    private $guard;

    public function __construct(LogReader $logs, ReportReader $reports, DayGuard $guard)
    {
        $this->logs = $logs;
        $this->reports = $reports;
        $this->guard = $guard;
    }

    /**
     * @return string|null YYYY-MM-DD, null if there is no day to calculate
     */
    public function getEarliestDay(int $idSite, SiteDays $days): ?string
    {
        $oldestVisit = $this->logs->getOldestVisitTime($idSite);
        if ($oldestVisit === null) {
            return null;
        }

        $oldestDay = $days->dayOf($oldestVisit);
        $firstComplete = $this->guard->isComplete($idSite, $oldestDay, $days) ? $oldestDay : SiteDays::next($oldestDay);
        $firstDayKept = $this->firstDayKept();
        if ($firstDayKept !== null) {
            $firstComplete = max($firstComplete, Date::factory($firstDayKept)->addDay(self::DAYS_BEFORE_DELETION)->toString());
        }

        if ($firstComplete === $oldestDay && !$this->reports->hasVisitsBefore($idSite, $oldestDay)) {
            return $oldestDay;
        }
        $earliest = EarliestDay::startOfWholePeriods($firstComplete);

        return $earliest <= $days->today() ? $earliest : null;
    }

    /**
     * @return string|null YYYY-MM-DD, the first day that Matomo's regular deletion of raw data leaves; null if it is off
     */
    public function firstDayKept(): ?string
    {
        $settings = PrivacyManager::getPurgeDataSettings();
        if (empty($settings['delete_logs_enable']) || empty($settings['delete_logs_older_than'])) {
            return null;
        }
        // the deletion cuts at midnight UTC, which is within a day of most websites
        return Date::factory('today')->subDay((int) $settings['delete_logs_older_than'])->addDay(1)->toString();
    }
}
