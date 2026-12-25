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
use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\GoalDefinition;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\Run;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\Summary;

class RunRepository
{
    public function add(Run $run): void
    {
        $columns = self::columns($run);
        Db::query(
            'INSERT INTO ' . self::table() . ' (' . implode(', ', array_keys($columns)) . ')
             VALUES (' . Common::getSqlStringFieldsArray($columns) . ')',
            array_values($columns)
        );
        $run->id = (int) Db::get()->lastInsertId();
    }

    /**
     * Saves the work on a run, unless somebody has given it another status since it was read.
     *
     * @param string $status the status it was read with
     */
    public function save(Run $run, string $status): bool
    {
        return $this->update($run, [$status], self::columns($run));
    }

    /**
     * Turns a run into another task and leaves the rest of it as it is stored, whatever the given copy says.
     *
     * @param string[] $from allowed only if the run has one of these status values
     */
    public function change(Run $run, array $from, array $columns): bool
    {
        return $this->update($run, $from, $columns);
    }

    /**
     * @param bool $lock hold the run until the end of the transaction, others wait to change it
     */
    public function find(int $idSite, int $idRun, bool $lock = false): ?Run
    {
        $row = Db::fetchRow(
            'SELECT * FROM ' . self::table() . ' WHERE idrun = ? AND idsite = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$idRun, $idSite]
        );
        return $row ? self::fromRow($row) : null;
    }

    /** @return Run[] latest first */
    public function findBySite(int $idSite): array
    {
        return array_map(
            [self::class, 'fromRow'],
            Db::fetchAll('SELECT * FROM ' . self::table() . ' WHERE idsite = ? ORDER BY idrun DESC', [$idSite])
        );
    }

    /**
     * @param string[] $status
     * @return Run[] oldest first
     */
    public function findByStatus(array $status): array
    {
        return array_map([self::class, 'fromRow'], Db::fetchAll(
            'SELECT * FROM ' . self::table() . ' WHERE status IN (' . Common::getSqlStringFieldsArray($status) . ') ORDER BY idrun',
            $status
        ));
    }

    /**
     * @param string[] $status only if the run has one of these status values
     */
    public function delete(Run $run, array $status): bool
    {
        $result = Db::query(
            'DELETE FROM ' . self::table() . ' WHERE idrun = ? AND status IN (' . Common::getSqlStringFieldsArray($status) . ')',
            array_merge([$run->id], $status)
        );
        return Db::get()->rowCount($result) > 0;
    }

    /**
     * Deletes the user's earlier previews for the same goal and days, also one that still searches. Read first and deleted by ID: a DELETE
     * with all conditions would also wait for other runs of the website that a step holds at the moment.
     */
    public function deleteReplacedBy(Run $run): void
    {
        $replaced = array_column(Db::fetchAll(
            'SELECT idrun FROM ' . self::table() . '
              WHERE idsite = ? AND idgoal = ? AND date_from = ? AND date_to = ? AND login = ? AND status IN (?, ?) AND idrun < ?',
            [$run->idSite, $run->idGoal, $run->dateFrom, $run->dateTo, $run->login, Run::PREVIEW, Run::PREVIEWED, $run->id]
        ), 'idrun');
        if ($replaced) {
            Db::query(
                'DELETE FROM ' . self::table() . ' WHERE idrun IN (' . Common::getSqlStringFieldsArray($replaced) . ') AND status IN (?, ?)',
                array_merge($replaced, [Run::PREVIEW, Run::PREVIEWED])
            );
        }
    }

    /**
     * Like Matomo, which keeps the raw data of a deleted website, it leaves the added conversions where they are.
     */
    public function deleteSite(int $idSite): void
    {
        Db::query(
            'DELETE r, c FROM ' . self::table() . ' r LEFT JOIN ' . Common::prefixTable(Tables::CONVERSION) . ' c ON c.idrun = r.idrun WHERE r.idsite = ?',
            [$idSite]
        );
    }

    /**
     * @return bool whether something changed, always true for a new status
     */
    private function update(Run $run, array $status, array $columns): bool
    {
        $result = Db::query(
            'UPDATE ' . self::table() . ' SET ' . implode(' = ?, ', array_keys($columns)) . ' = ?
              WHERE idrun = ? AND status IN (' . Common::getSqlStringFieldsArray($status) . ')',
            array_merge(array_values($columns), [$run->id], $status)
        );
        return Db::get()->rowCount($result) > 0;
    }

    private static function table(): string
    {
        return Common::prefixTable(Tables::RUN);
    }

    private static function columns(Run $run): array
    {
        return [
            'idsite' => $run->idSite,
            'idgoal' => $run->idGoal,
            'goal' => $run->goal->toJson(),
            'timezone' => $run->timezone,
            'date_from' => $run->dateFrom,
            'date_to' => $run->dateTo,
            'ts_from' => $run->tsFrom,
            'ts_to' => $run->tsTo,
            'status' => $run->status,
            'cursor_time' => $run->cursorTime,
            'cursor_idvisit' => $run->cursorIdVisit,
            'visits_total' => $run->visitsTotal,
            'visits_checked' => $run->visitsChecked,
            'result' => (string) json_encode($run->summary->toArray() + ['names_visits' => $run->namesVisits], JSON_PRESERVE_ZERO_FRACTION),
            'login' => $run->login,
            'ts_created' => $run->created,
            'ts_added' => $run->added,
            'ts_undone' => $run->undone,
            'error' => $run->error,
        ];
    }

    private static function fromRow(array $row): Run
    {
        $run = new Run();
        $run->id = (int) $row['idrun'];
        $run->idSite = (int) $row['idsite'];
        $run->idGoal = (int) $row['idgoal'];
        $run->goal = GoalDefinition::fromJson($row['goal']);
        $run->timezone = $row['timezone'];
        $run->dateFrom = $row['date_from'];
        $run->dateTo = $row['date_to'];
        $run->tsFrom = $row['ts_from'];
        $run->tsTo = $row['ts_to'];
        $run->status = $row['status'];
        $run->cursorTime = $row['cursor_time'];
        $run->cursorIdVisit = (int) $row['cursor_idvisit'];
        $run->visitsTotal = (int) $row['visits_total'];
        $run->visitsChecked = (int) $row['visits_checked'];
        $result = json_decode((string) $row['result'], true);
        $run->summary = Summary::fromArray(is_array($result) ? $result : []);
        $run->namesVisits = $result['names_visits'] ?? false; // missing: an earlier version has worked on this run
        $run->login = $row['login'];
        $run->created = $row['ts_created'];
        $run->added = $row['ts_added'];
        $run->undone = $row['ts_undone'];
        $run->error = $row['error'];
        return $run;
    }
}
