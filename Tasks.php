<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals;

use Piwik\Container\StaticContainer;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\DueReports;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\RunService;

class Tasks extends \Piwik\Plugin\Tasks
{
    private const SECONDS = 600;

    public function schedule()
    {
        // before Matomo processes reports, so that they contain the new conversions
        $this->hourly('continueRuns', null, self::HIGH_PRIORITY);
        // before Matomo deletes raw data, which has a low priority
        $this->hourly('processDueReports', null, self::HIGH_PRIORITY);
        $this->daily('deleteOldPreviews', null, self::LOWEST_PRIORITY);
    }

    /**
     * Goes on with all runs that nobody has open in the browser.
     */
    public function continueRuns(): void
    {
        StaticContainer::get(RunService::class)->advanceAll(self::seconds());
    }

    /**
     * Processes the reports of the runs again before Matomo deletes their raw data.
     */
    public function processDueReports(): void
    {
        StaticContainer::get(DueReports::class)->process(self::seconds());
    }

    public function deleteOldPreviews(): void
    {
        StaticContainer::get(RunService::class)->deleteOldPreviews();
    }

    private static function seconds(): float
    {
        // Matomo can also run its tasks in a web request, which PHP ends after a while
        $limit = function_exists('ini_get') ? (int) ini_get('max_execution_time') : 30;

        return $limit > 0 ? min(self::SECONDS, $limit / 3) : self::SECONDS;
    }
}
