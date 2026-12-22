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

/**
 * The channel of a conversion. For new conversions Matomo reads it from a cookie that keeps a visitor's last channel for
 * six months. Afterwards the visitor's earlier visits say the same.
 */
class AttributionReader
{
    /** as long as Matomo's referrer cookie */
    private const SECONDS = 15768000;

    /** @var string[]|null */
    private $columns;

    /**
     * @param array<int, array> $visits idvisitor, referer_type and visit_first_action_time by idvisit
     * @param array<int, \Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\Hit[]> $hitsByVisit
     * @return array<int, array> the channel's columns by idvisit, only for direct entries with an earlier channel
     */
    public function getChannels(int $idSite, array $visits, array $hitsByVisit): array
    {
        $direct = array_filter($visits, static function (array $visit): bool {
            return (int) ($visit['referer_type'] ?? 0) === Common::REFERRER_TYPE_DIRECT_ENTRY;
        });
        if (!$direct) {
            return [];
        }

        $before = array_column($direct, 'visit_first_action_time');
        $visitors = array_values(array_unique(array_column($direct, 'idvisitor')));
        $earlier = Db::fetchAll(
            'SELECT idvisit, idvisitor, visit_last_action_time FROM ' . Common::prefixTable('log_visit') . '
              WHERE idsite = ? AND idvisitor IN (' . Common::getSqlStringFieldsArray($visitors) . ')
                AND visit_last_action_time >= ? AND visit_last_action_time < ? AND referer_type <> ?
              ORDER BY visit_last_action_time',
            array_merge([$idSite], $visitors, [self::sixMonthsBefore(min($before)), max($before), Common::REFERRER_TYPE_DIRECT_ENTRY])
        );
        $byVisitor = [];
        foreach ($earlier as $visit) {
            $byVisitor[bin2hex($visit['idvisitor'])][] = $visit;
        }

        $sources = [];
        foreach ($direct as $idVisit => $visit) {
            $oldest = self::sixMonthsBefore($hitsByVisit[$idVisit][0]->serverTime);
            foreach ($byVisitor[bin2hex($visit['idvisitor'])] ?? [] as $candidate) {
                $time = $candidate['visit_last_action_time'];
                if ($time >= $oldest && $time < $visit['visit_first_action_time']) {
                    $sources[$idVisit] = (int) $candidate['idvisit'];
                }
            }
        }
        if (!$sources) {
            return [];
        }

        $rows = array_column(Db::fetchAll(
            'SELECT idvisit, `' . implode('`, `', $this->columns()) . '` FROM ' . Common::prefixTable('log_visit') . '
              WHERE idvisit IN (' . implode(',', array_unique($sources)) . ')'
        ), null, 'idvisit');
        $channels = [];
        foreach ($sources as $idVisit => $source) {
            if (isset($rows[$source])) {
                $channels[$idVisit] = array_diff_key($rows[$source], ['idvisit' => 1]);
            }
        }
        return $channels;
    }

    /**
     * Matomo's channel columns, and the campaign columns of Marketing Campaigns Reporting.
     *
     * @return string[]
     */
    private function columns(): array
    {
        if ($this->columns === null) {
            $shared = array_intersect_key(
                DbHelper::getTableColumns(Common::prefixTable('log_visit')),
                DbHelper::getTableColumns(Common::prefixTable('log_conversion'))
            );
            $this->columns = array_values(array_filter(array_keys($shared), static function (string $column): bool {
                return strpos($column, 'referer_') === 0 || strpos($column, 'campaign_') === 0;
            }));
        }
        return $this->columns;
    }

    private static function sixMonthsBefore(string $time): string
    {
        return gmdate('Y-m-d H:i:s', (int) strtotime($time . ' UTC') - self::SECONDS);
    }
}
