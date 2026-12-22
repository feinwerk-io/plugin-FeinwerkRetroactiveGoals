<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Run;

use Piwik\Access;
use Piwik\API\Request;
use Piwik\Archive\ArchiveInvalidator;
use Piwik\Common;
use Piwik\Date;
use Piwik\Db;
use Piwik\Plugin\Archiver;

/**
 * Tells Matomo to process the reports of the changed days again.
 */
class Recalculation
{
    /** @var ArchiveInvalidator */
    private $invalidator;

    public function __construct(ArchiveInvalidator $invalidator)
    {
        $this->invalidator = $invalidator;
    }

    /**
     * Whole reports and not only those of the Goals plugin: conversions appear in the reports of most plugins.
     *
     * @param string[] $days YYYY-MM-DD
     */
    public function request(int $idSite, array $days): void
    {
        if ($days) {
            // reports with segments of other users belong to it, whoever started the run
            Access::doAsSuperUser(function () use ($idSite, $days) {
                $this->invalidator->markArchivesAsInvalidated([$idSite], array_map([Date::class, 'factory'], $days), false);
            });
        }
    }

    /**
     * Processes one report now, as opening it would do.
     *
     * @param int $period as Matomo stores it, with its name in $periodName
     * @param string $doneFlag under which Matomo stores the report: `done`, the hash of the segment and, if the report
     *                         holds only one plugin, a point and its name
     */
    public function processNow(int $idSite, int $period, string $periodName, string $day, string $doneFlag, string $segment): void
    {
        $plugin = explode('.', $doneFlag)[1] ?? '';
        $withDependent = Archiver::$ARCHIVE_DEPENDENT;
        // reports of a single plugin are processed one by one, also those for new and returning visitors
        Archiver::$ARCHIVE_DEPENDENT = $withDependent && $plugin === '';
        try {
            Request::processRequest('CoreAdminHome.archiveReports', [
                'idSite' => $idSite,
                'period' => $periodName,
                'date' => $day,
                'segment' => $segment,
                'plugin' => $plugin,
                'format' => 'original',
            ], []);
        } finally {
            Archiver::$ARCHIVE_DEPENDENT = $withDependent;
        }
        // otherwise the first cron job, set up perhaps years later, would process it again without the raw data
        Db::query(
            'DELETE FROM ' . Common::prefixTable('archive_invalidations') . '
              WHERE idsite = ? AND period = ? AND date1 = ? AND name = ? AND status = ?',
            [$idSite, $period, $day, $doneFlag, ArchiveInvalidator::INVALIDATION_STATUS_QUEUED]
        );
    }
}
