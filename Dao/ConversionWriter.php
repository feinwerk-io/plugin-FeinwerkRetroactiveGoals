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
use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\Hit;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\Run;

/**
 * Adds conversions to Matomo's raw data and removes them again. The caller opens the transaction.
 *
 * It writes the rows itself instead of tracking them: no plugin is told about a new conversion, so none of them sends
 * old conversions to ad networks.
 */
class ConversionWriter
{
    // how a run left log_visit.visit_goal_converted
    private const FLAG_UNTOUCHED = 0;
    private const FLAG_WAS_ZERO = 1;
    private const FLAG_WAS_NULL = 2;

    private const ROWS_PER_INSERT = 200;

    /** @var LogReader */
    private $logs;
    /** @var AttributionReader */
    private $attribution;
    /** @var string[]|null columns that log_visit and log_conversion share */
    private $visitColumns;

    public function __construct(LogReader $logs, AttributionReader $attribution)
    {
        $this->logs = $logs;
        $this->attribution = $attribution;
    }

    /**
     * @param array<int, Hit[]> $hitsByVisit
     * @return array{0: array<int, Hit[]>, 1: array<int, bool>} the added ones by visit, and for each of these visits
     *                                                          whether Matomo counts it as converted only now
     */
    public function add(Run $run, array $hitsByVisit): array
    {
        $visits = $this->lockVisits(array_keys($hitsByVisit));
        $channels = $this->attribution->getChannels($run->idSite, $visits, $hitsByVisit);
        $urls = $this->logs->getActionNames(self::urlsOf($hitsByVisit));

        $conversions = [];
        foreach (array_intersect_key($hitsByVisit, $visits) as $idVisit => $hits) {
            $visit = array_intersect_key($visits[$idVisit], array_flip($this->visitColumns()));
            foreach ($hits as $hit) {
                $conversions[] = [
                    'idgoal' => $run->idGoal,
                    'buster' => $hit->buster,
                    'server_time' => $hit->serverTime,
                    'idaction_url' => $hit->idActionUrl,
                    'idlink_va' => $hit->idLinkVa,
                    'url' => $urls[(int) $hit->idActionUrl] ?? '',
                    'revenue' => $hit->revenue,
                    'pageviews_before' => min($hit->pageviewsBefore, 65535),
                ] + ($channels[$idVisit] ?? []) + $visit;
            }
        }
        self::insert('log_conversion', $conversions);

        $added = $this->keepAdded($run, $hitsByVisit);
        $flags = $this->setConverted($visits, array_keys($added));
        $this->remember($run, $added, $flags);

        return [$added, array_map(static function (int $idVisit) use ($visits): bool {
            return empty($visits[$idVisit]['visit_goal_converted']);
        }, array_combine(array_keys($added), array_keys($added)))];
    }

    /**
     * Removes the next conversions of a run in a period.
     *
     * @param string $from UTC
     * @param string $to first moment after the period, UTC
     * @return int[] the visit of each of the run's records handled, fewer than the limit = nothing left
     */
    public function remove(Run $run, string $from, string $to, int $limit): array
    {
        $own = Common::prefixTable(Tables::CONVERSION);
        $conversion = Common::prefixTable('log_conversion');
        $visit = Common::prefixTable('log_visit');

        $records = Db::fetchAll(
            "SELECT idvisit, buster, flag_set FROM `$own` WHERE idrun = ? AND server_time >= ? AND server_time < ?
              ORDER BY server_time LIMIT $limit FOR UPDATE",
            [$run->id, $from, $to]
        );
        if (!$records) {
            return [];
        }
        $visitOfRecord = array_map('intval', array_column($records, 'idvisit'));
        $idVisits = implode(',', array_unique($visitOfRecord));
        $keys = implode(',', array_map(static function (array $record): string {
            return '(' . (int) $record['idvisit'] . ',' . $record['buster'] . ')';
        }, $records));

        // only what is still the added conversion
        Db::query(
            "DELETE c FROM `$conversion` c
              INNER JOIN `$own` o ON o.idvisit = c.idvisit AND o.idgoal = c.idgoal AND o.buster = c.buster
                     AND o.idlink_va = c.idlink_va AND o.server_time = c.server_time
              WHERE o.idrun = ? AND o.idvisit IN ($idVisits) AND (o.idvisit, o.buster) IN ($keys)",
            [$run->id]
        );
        Db::query("DELETE FROM `$own` WHERE idrun = ? AND idvisit IN ($idVisits) AND (idvisit, buster) IN ($keys)", [$run->id]);

        foreach ([self::FLAG_WAS_ZERO => '0', self::FLAG_WAS_NULL => 'NULL'] as $flag => $value) {
            $flagged = array_unique(array_map('intval', array_column(array_filter($records, static function (array $record) use ($flag): bool {
                return (int) $record['flag_set'] === $flag;
            }), 'idvisit')));
            if ($flagged) {
                // a cart (idgoal -1) is no conversion of the visit
                Db::query(
                    "UPDATE `$visit` v SET v.visit_goal_converted = $value
                      WHERE v.idvisit IN (" . implode(',', $flagged) . ")
                        AND NOT EXISTS (SELECT 1 FROM `$conversion` c WHERE c.idvisit = v.idvisit AND c.idgoal >= 0)"
                );
            }
        }
        return $visitOfRecord;
    }

    /**
     * @param int[] $idVisits
     * @return array<int, array> by idvisit: the columns of the conversion, and what the attribution and flag need
     */
    private function lockVisits(array $idVisits): array
    {
        $columns = array_unique(array_merge($this->visitColumns(), ['visit_first_action_time', 'visit_goal_converted']));
        $rows = Db::fetchAll(
            'SELECT `' . implode('`, `', $columns) . '` FROM ' . Common::prefixTable('log_visit') . '
              WHERE idvisit IN (' . implode(',', array_map('intval', $idVisits)) . ') FOR UPDATE'
        );
        return array_column($rows, null, 'idvisit');
    }

    /**
     * Matomo and its plugins copy visit columns with the same name into a conversion.
     *
     * @return string[]
     */
    private function visitColumns(): array
    {
        if ($this->visitColumns === null) {
            $this->visitColumns = array_keys(array_intersect_key(
                DbHelper::getTableColumns(Common::prefixTable('log_visit')),
                DbHelper::getTableColumns(Common::prefixTable('log_conversion'))
            ));
        }
        return $this->visitColumns;
    }

    /**
     * The tracker may have stored a conversion of its own under the same key since the search: that one stays.
     *
     * @param array<int, Hit[]> $hitsByVisit
     * @return array<int, Hit[]>
     */
    private function keepAdded(Run $run, array $hitsByVisit): array
    {
        $stored = $this->logs->getConversions($run->idGoal, array_keys($hitsByVisit));
        $added = [];
        foreach ($hitsByVisit as $idVisit => $hits) {
            $keys = [];
            foreach ($stored[$idVisit] ?? [] as $conversion) {
                $keys[$conversion['buster'] . ' ' . $conversion['idlink_va']] = true;
            }
            foreach ($hits as $hit) {
                if (isset($keys[$hit->buster . ' ' . $hit->idLinkVa])) {
                    $added[$idVisit][] = $hit;
                }
            }
        }
        return $added;
    }

    /**
     * @param int[] $idVisits
     * @return array<int, int> FLAG_ value by idvisit
     */
    private function setConverted(array $visits, array $idVisits): array
    {
        $flags = [];
        $new = [];
        foreach ($idVisits as $idVisit) {
            $value = $visits[$idVisit]['visit_goal_converted'];
            if (empty($value)) {
                $flags[$idVisit] = $value === null ? self::FLAG_WAS_NULL : self::FLAG_WAS_ZERO;
                $new[] = $idVisit;
            }
        }
        if ($new) {
            Db::query('UPDATE ' . Common::prefixTable('log_visit') . ' SET visit_goal_converted = 1 WHERE idvisit IN (' . implode(',', $new) . ')');
        }

        // set by an earlier run: whichever run is undone last resets it
        $others = array_diff($idVisits, $new);
        if ($others) {
            $rows = Db::fetchAll('SELECT idvisit, MAX(flag_set) AS flag_set FROM ' . Common::prefixTable(Tables::CONVERSION) . '
                                   WHERE idvisit IN (' . implode(',', $others) . ') GROUP BY idvisit');
            foreach ($rows as $row) {
                $flags[(int) $row['idvisit']] = (int) $row['flag_set'];
            }
        }
        return $flags;
    }

    private function remember(Run $run, array $added, array $flags): void
    {
        $records = [];
        foreach ($added as $idVisit => $hits) {
            foreach ($hits as $hit) {
                $records[] = [
                    'idvisit' => $idVisit,
                    'idgoal' => $run->idGoal,
                    'buster' => $hit->buster,
                    'idrun' => $run->id,
                    'idlink_va' => $hit->idLinkVa,
                    'server_time' => $hit->serverTime,
                    'flag_set' => $flags[$idVisit] ?? self::FLAG_UNTOUCHED,
                ];
            }
        }
        self::insert(Tables::CONVERSION, $records);
    }

    private static function insert(string $table, array $rows): void
    {
        foreach (array_chunk($rows, self::ROWS_PER_INSERT) as $chunk) {
            $columns = array_keys($chunk[0]);
            $values = '(' . Common::getSqlStringFieldsArray($columns) . ')';
            $bind = [];
            foreach ($chunk as $row) {
                foreach ($columns as $column) {
                    $bind[] = $row[$column];
                }
            }
            Db::query(
                'INSERT IGNORE INTO ' . Common::prefixTable($table) . ' (`' . implode('`, `', $columns) . '`)
                 VALUES ' . implode(', ', array_fill(0, count($chunk), $values)),
                $bind
            );
        }
    }

    /** @return int[] */
    private static function urlsOf(array $hitsByVisit): array
    {
        $ids = [];
        foreach ($hitsByVisit as $hits) {
            foreach ($hits as $hit) {
                $ids[(int) $hit->idActionUrl] = (int) $hit->idActionUrl;
            }
        }
        return $ids;
    }
}
