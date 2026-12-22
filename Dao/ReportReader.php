<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Dao;

use Piwik\Common;
use Piwik\DataAccess\ArchiveTableCreator;
use Piwik\DataAccess\ArchiveWriter;
use Piwik\Date;
use Piwik\Db;

/**
 * Reads from Matomo's report archives which numbers are there, without ever starting to process a report.
 */
class ReportReader
{
    public const DAY = 1;
    public const WEEK = 2;
    public const MONTH = 3;
    public const YEAR = 4;

    /**
     * The latest reports (all visits, no segment) of the days, weeks, months or years that begin in a month.
     *
     * @param int $period DAY, WEEK, MONTH or YEAR
     * @param string $month YYYY-MM
     * @return array<string, array{visits: int, has_no_content: bool, is_outdated: bool}> by first day; `has_no_content` =
     *         Matomo takes the report for finished, but its tables are not there: it had no visits, or its content was
     *         deleted; `is_outdated` = Matomo processes the report again the next time somebody needs it
     */
    public function getReports(int $idSite, int $period, string $month): array
    {
        $table = Common::prefixTable('archive_numeric_' . str_replace('-', '_', $month));
        if (!in_array($table, ArchiveTableCreator::getTablesArchivesInstalled(ArchiveTableCreator::NUMERIC_TABLE), true)) {
            return [];
        }
        $archives = Db::fetchAll(
            "SELECT done.idarchive, done.date1, done.name, done.value AS state, visits.value AS visits
               FROM `$table` done
               LEFT JOIN `$table` visits ON visits.idarchive = done.idarchive AND visits.name = 'nb_visits'
              WHERE done.idsite = ? AND done.period = ? AND done.date1 >= ? AND done.date1 < ? AND done.name IN ('done', 'done.VisitsSummary')
              ORDER BY done.idarchive",
            [$idSite, $period, $month . '-01', gmdate('Y-m-d', (int) strtotime($month . '-01 +1 month UTC'))]
        );
        $reports = [];
        $finished = [];
        foreach ($archives as $archive) {
            $day = $archive['date1'];
            $reports[$day] = $reports[$day] ?? ['visits' => 0, 'has_no_content' => false, 'is_outdated' => false];
            if ($archive['visits'] !== null) {
                $reports[$day]['visits'] = (int) $archive['visits'];
                $reports[$day]['is_outdated'] = (int) $archive['state'] === ArchiveWriter::DONE_INVALIDATED;
            }
            if ($archive['name'] === 'done') {
                // only a finished report is used as it is, all others are processed again
                $finished[$day] = (int) $archive['state'] === ArchiveWriter::DONE_OK ? (int) $archive['idarchive'] : null;
            }
        }
        $finished = array_filter($finished);
        foreach (array_diff($finished, $this->withContent($month, $finished)) as $day => $idArchive) {
            $reports[$day]['has_no_content'] = true;
        }
        return $reports;
    }

    /**
     * The reports, with and without segment, that Matomo processes again the next time somebody needs them.
     *
     * @param int $period DAY, WEEK, MONTH or YEAR
     * @param string $month YYYY-MM in which they begin
     * @return array<string, string[]> the names Matomo marks them with (`done`, hash of the segment, plugin) by first day
     */
    public function getOutdated(int $idSite, int $period, string $month): array
    {
        $table = Common::prefixTable('archive_numeric_' . str_replace('-', '_', $month));
        if (!in_array($table, ArchiveTableCreator::getTablesArchivesInstalled(ArchiveTableCreator::NUMERIC_TABLE), true)) {
            return [];
        }
        $latest = [];
        $archives = Db::fetchAll(
            "SELECT date1, name, value FROM `$table`
              WHERE idsite = ? AND period = ? AND date1 >= ? AND date1 < ? AND name LIKE 'done%'
              ORDER BY idarchive",
            [$idSite, $period, $month . '-01', gmdate('Y-m-d', (int) strtotime($month . '-01 +1 month UTC'))]
        );
        foreach ($archives as $archive) {
            $latest[$archive['date1']][$archive['name']] = (int) $archive['value'];
        }
        $outdated = [];
        foreach ($latest as $day => $states) {
            foreach (array_keys($states, ArchiveWriter::DONE_INVALIDATED, true) as $name) {
                $whole = explode('.', $name)[0];
                if ($name === $whole || !isset($states[$whole])) { // the whole report includes that of a single plugin
                    $outdated[$day][] = $name;
                }
            }
        }
        return $outdated;
    }

    /**
     * @param int[] $idArchives
     * @return int[] those with at least one table of a report
     */
    private function withContent(string $month, array $idArchives): array
    {
        $table = Common::prefixTable('archive_blob_' . str_replace('-', '_', $month));
        if (!$idArchives || !in_array($table, ArchiveTableCreator::getTablesArchivesInstalled(ArchiveTableCreator::BLOB_TABLE), true)) {
            return [];
        }
        $found = Db::fetchAll("SELECT DISTINCT idarchive FROM `$table` WHERE idarchive IN (" . implode(',', $idArchives) . ')');
        return array_map('intval', array_column($found, 'idarchive'));
    }

    /**
     * Whether any report with visits exists for a time before the day.
     */
    public function hasVisitsBefore(int $idSite, string $day): bool
    {
        $lastMonth = ArchiveTableCreator::getTableMonthFromDate(Date::factory($day));
        $tables = ArchiveTableCreator::getTablesArchivesInstalled(ArchiveTableCreator::NUMERIC_TABLE);
        rsort($tables);
        foreach ($tables as $table) {
            if (ArchiveTableCreator::getDateFromTableName($table) > $lastMonth) {
                continue;
            }
            $found = Db::fetchOne(
                "SELECT 1 FROM `$table`
                  WHERE idsite = ? AND date1 < ? AND period = ? AND name = 'nb_visits' AND value > 0 LIMIT 1",
                [$idSite, $day, self::DAY]
            );
            if ($found) {
                return true;
            }
        }
        return false;
    }
}
