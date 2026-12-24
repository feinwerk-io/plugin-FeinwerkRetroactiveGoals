<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Dao;

use Piwik\Common;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Tracker\PageUrl;

/**
 * Reads Matomo's raw data, always through an index: visits by website and time, the rest by visit or primary key.
 */
class LogReader
{
    /** columns of log_link_visit_action that belong to core plugins which may never have been installed */
    private const OPTIONAL_ACTION_COLUMNS = ['idaction_event_category', 'idaction_event_action', 'idaction_content_name'];

    /** @var string|null */
    private $optionalActionColumns;

    /**
     * The next visits of a period, those with the latest last action first.
     *
     * @param string $time last action of the visit read last; to begin with, the first moment after the period
     * @param int $idVisit the visit read last, 0 to begin with
     * @return array[] idvisit, visit_last_action_time
     */
    public function getVisits(int $idSite, string $from, string $time, int $idVisit, int $limit): array
    {
        return Db::fetchAll(
            'SELECT idvisit, visit_last_action_time FROM ' . Common::prefixTable('log_visit') . '
              WHERE idsite = ? AND visit_last_action_time >= ? AND visit_last_action_time <= ?
                AND NOT (visit_last_action_time = ? AND idvisit >= ?)
              ORDER BY visit_last_action_time DESC, idvisit DESC
              LIMIT ' . $limit,
            [$idSite, $from, $time, $time, $idVisit]
        );
    }

    /**
     * @param int[] $idVisits
     * @return array<int, bool> those that are still there and had their last action before the time, by idvisit
     */
    public function endedBefore(array $idVisits, string $time): array
    {
        if (!$idVisits) {
            return [];
        }
        $rows = Db::fetchAll(
            'SELECT idvisit FROM ' . Common::prefixTable('log_visit') . '
              WHERE idvisit IN (' . self::ids($idVisits) . ') AND visit_last_action_time < ?',
            [$time]
        );
        return array_fill_keys(array_map('intval', array_column($rows, 'idvisit')), true);
    }

    public function countVisits(int $idSite, string $from, string $to): int
    {
        return (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . Common::prefixTable('log_visit') . '
              WHERE idsite = ? AND visit_last_action_time >= ? AND visit_last_action_time < ?',
            [$idSite, $from, $to]
        );
    }

    /**
     * @return string|null time of the oldest visit that is still there, UTC
     */
    public function getOldestVisitTime(int $idSite): ?string
    {
        $time = Db::fetchOne(
            'SELECT visit_last_action_time FROM ' . Common::prefixTable('log_visit') . '
              WHERE idsite = ? ORDER BY visit_last_action_time LIMIT 1',
            [$idSite]
        );
        return $time ? (string) $time : null;
    }

    /**
     * @param int[] $idVisits
     * @return array<int, int> number of actions by idvisit
     */
    public function countActions(array $idVisits): array
    {
        $rows = Db::fetchAll(
            'SELECT idvisit, COUNT(*) AS actions FROM ' . Common::prefixTable('log_link_visit_action') . '
              WHERE idvisit IN (' . self::ids($idVisits) . ') GROUP BY idvisit'
        );
        return array_map('intval', array_column($rows, 'actions', 'idvisit'));
    }

    /**
     * @param int[] $idVisits
     * @return array<int, array[]> actions by idvisit, as they arrived: so Matomo decided which one converts, also when
     *                             requests came late with an earlier time
     */
    public function getActions(array $idVisits): array
    {
        $rows = Db::fetchAll(
            'SELECT lva.idvisit, lva.idlink_va, lva.server_time, lva.idaction_url, lva.idaction_name, lva.custom_float,
                    ' . $this->optionalActionColumns() . ', la.type AS url_type
               FROM ' . Common::prefixTable('log_link_visit_action') . ' lva
               LEFT JOIN ' . Common::prefixTable('log_action') . ' la ON la.idaction = lva.idaction_url
              WHERE lva.idvisit IN (' . self::ids($idVisits) . ')
              ORDER BY lva.idvisit, lva.idlink_va'
        );
        return self::byVisit($rows);
    }

    /**
     * @param int[] $idVisits
     * @return array<int, array[]> the goal's conversions by idvisit
     */
    public function getConversions(int $idGoal, array $idVisits): array
    {
        return self::byVisit(Db::fetchAll(
            'SELECT idvisit, idlink_va, server_time, buster FROM ' . Common::prefixTable('log_conversion') . '
              WHERE idvisit IN (' . self::ids($idVisits) . ') AND idgoal = ?',
            [$idGoal]
        ));
    }

    /**
     * @param int[] $idActions
     * @return array<int, string> page titles, event names and complete URLs by idaction
     */
    public function getActionNames(array $idActions): array
    {
        if (!$idActions) {
            return [];
        }
        $names = [];
        $rows = Db::fetchAll(
            'SELECT idaction, name, url_prefix FROM ' . Common::prefixTable('log_action') . '
              WHERE idaction IN (' . self::ids($idActions) . ')'
        );
        foreach ($rows as $row) {
            $names[(int) $row['idaction']] = self::completeName($row);
        }
        return $names;
    }

    /**
     * @param int[] $idVisits
     * @return array<int, string> time of the first action by idvisit, UTC
     */
    public function getVisitStarts(array $idVisits): array
    {
        $rows = Db::fetchAll(
            'SELECT idvisit, visit_first_action_time FROM ' . Common::prefixTable('log_visit') . '
              WHERE idvisit IN (' . self::ids($idVisits) . ')'
        );
        return array_map('strval', array_column($rows, 'visit_first_action_time', 'idvisit'));
    }

    /**
     * @param int[] $idVisits
     * @return array<int, bool> whether Matomo counts the visit as converted, by idvisit
     */
    public function getConvertedFlags(array $idVisits): array
    {
        $flags = [];
        $rows = Db::fetchAll(
            'SELECT idvisit, visit_goal_converted FROM ' . Common::prefixTable('log_visit') . '
              WHERE idvisit IN (' . self::ids($idVisits) . ')'
        );
        foreach ($rows as $row) {
            $flags[(int) $row['idvisit']] = !empty($row['visit_goal_converted']);
        }
        return $flags;
    }

    /**
     * @param int[] $idLinkVas
     * @param string $column the action that is looked for, a column of log_link_visit_action; where it is empty, as the
     *                       URL of a site search or of a page view without a valid one, the action's name takes its place
     *                       (the search term, the page title)
     * @return array<int, array{server_time: string, name: string}> by idlink_va; deleted actions are missing
     */
    public function getMatchedActions(array $idLinkVas, string $column): array
    {
        $rows = Db::fetchAll(
            "SELECT idlink_va, server_time, COALESCE(NULLIF(`$column`, 0), idaction_name) AS idaction FROM " . Common::prefixTable('log_link_visit_action') . '
              WHERE idlink_va IN (' . self::ids($idLinkVas) . ')'
        );
        $names = $this->getActionNames(array_column($rows, 'idaction'));
        $actions = [];
        foreach ($rows as $row) {
            $actions[(int) $row['idlink_va']] = ['server_time' => $row['server_time'], 'name' => $names[(int) $row['idaction']] ?? ''];
        }
        return $actions;
    }

    /**
     * @param array $row name and url_prefix of log_action
     */
    public static function completeName(array $row): string
    {
        $prefix = $row['url_prefix'] === null ? false : array_search((int) $row['url_prefix'], PageUrl::$urlPrefixMap, true);

        return ($prefix === false ? '' : $prefix) . $row['name'];
    }

    private function optionalActionColumns(): string
    {
        if ($this->optionalActionColumns === null) {
            $installed = DbHelper::getTableColumns(Common::prefixTable('log_link_visit_action'));
            $this->optionalActionColumns = implode(', ', array_map(static function (string $column) use ($installed): string {
                return isset($installed[$column]) ? 'lva.' . $column : 'NULL AS ' . $column;
            }, self::OPTIONAL_ACTION_COLUMNS));
        }
        return $this->optionalActionColumns;
    }

    private static function byVisit(array $rows): array
    {
        $byVisit = [];
        foreach ($rows as $row) {
            $byVisit[(int) $row['idvisit']][] = $row;
        }
        return $byVisit;
    }

    private static function ids(array $ids): string
    {
        return implode(',', array_map('intval', $ids)) ?: '0';
    }
}
