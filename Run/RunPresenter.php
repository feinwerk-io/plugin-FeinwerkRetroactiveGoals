<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Run;

use Piwik\Date;
use Piwik\Plugin\Manager;
use Piwik\Piwik;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\LogReader;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\VisitMatcher;
use Piwik\Plugins\Live\Live;

/**
 * Runs as the API returns them.
 */
class RunPresenter
{
    /** @var RunService */
    private $service;
    /** @var LogReader */
    private $logs;

    /** @var array<string, string|null> by website and time zone, so that a list of runs asks only once */
    private $earliestDays = [];

    public function __construct(RunService $service, LogReader $logs)
    {
        $this->service = $service;
        $this->logs = $logs;
    }

    public function overview(Run $run): array
    {
        return [
            'idrun' => $run->id,
            'idsite' => $run->idSite,
            'idgoal' => $run->idGoal,
            'goal_name' => $run->goal->name,
            'start_date' => $run->dateFrom,
            'end_date' => $run->dateTo,
            'status' => $run->status,
            'is_working' => in_array($run->status, Run::WORKING, true),
            'visits_total' => max($run->visitsTotal, $run->visitsChecked),
            'visits_checked' => $run->visitsChecked,
            'conversions' => (int) $run->summary->total('conversions'),
            'visits' => (int) $run->summary->total('visits'),
            'newly_converted_visits' => (int) $run->summary->total('newly_converted'),
            'revenue' => $run->summary->total('revenue'),
            'login' => $run->login,
            'created' => $run->created,
            'created_local_time' => self::localTime($run->created, $run->timezone),
            'added' => $run->added,
            'undone' => $run->undone,
            'days_left' => $this->service->countDaysLeft($run),
            'error' => self::errorFor($run),
            'can_add' => $run->status === Run::PREVIEWED && $run->summary->days() !== [],
            'can_undo' => $this->service->canUndo($run, $this->earliestDay($run)),
        ];
    }

    /** The texts of database errors name tables and queries. */
    private static function errorFor(Run $run): ?string
    {
        $isInternal = $run->error !== null && strpos($run->error, Run::INTERNAL_ERROR) === 0;

        return $isInternal && !Piwik::hasUserSuperUserAccess()
            ? Piwik::translate('FeinwerkRetroactiveGoals_InternalError') : $run->error;
    }

    public function details(Run $run): array
    {
        $summary = $run->summary->toArray();
        $days = [];
        foreach ($summary['days'] as $date => $sum) {
            $days[] = [
                'date' => $date,
                'conversions' => $sum['conversions'],
                'visits' => $sum['visits'],
                'newly_converted_visits' => $sum['newly_converted'],
                'revenue' => $sum['revenue'],
            ];
        }
        $overview = $this->overview($run);
        if ($overview['can_undo'] && !$overview['is_working']) { // pages ask for a working run every few seconds
            $overview['can_undo'] = $this->service->canProcessAnyDayAgain($run);
        }

        return $overview + [
            'days' => $days,
            'skipped_days' => self::conversionsByDay($summary['skipped']),
            'kept_days' => self::conversionsByDay($summary['kept']),
            'examples' => self::isVisitsLogEnabled($run->idSite) ? $this->examples($run, $summary['examples']) : [],
        ];
    }

    private static function conversionsByDay(array $sums): array
    {
        $days = [];
        foreach ($sums as $date => $conversions) {
            $days[] = ['date' => $date, 'conversions' => $conversions];
        }
        return $days;
    }

    /**
     * Reads what the visitors did from the raw data each time, so that nothing of it outlives a deleted visit.
     */
    private function examples(Run $run, array $stored): array
    {
        $actions = $stored ? $this->logs->getMatchedActions(array_column($stored, 'idlink_va'), VisitMatcher::columnToMatch($run->goal)) : [];
        $examples = [];
        foreach ($stored as $example) {
            $action = $actions[$example['idlink_va']] ?? null;
            if ($action !== null) {
                $examples[] = [
                    'idvisit' => $example['idvisit'],
                    'server_time' => $action['server_time'],
                    'local_time' => self::localTime($action['server_time'], $run->timezone),
                    'matched' => $action['name'],
                    'revenue' => $example['revenue'],
                ];
            }
        }
        usort($examples, static function (array $a, array $b): int {
            return $b['server_time'] <=> $a['server_time'];
        });
        return $examples;
    }

    private static function localTime(string $utc, string $timezone): string
    {
        return gmdate('Y-m-d H:i:s', Date::adjustForTimezone((int) strtotime($utc . ' UTC'), $timezone));
    }

    private function earliestDay(Run $run): ?string
    {
        $key = "{$run->idSite} {$run->timezone}";
        if (!array_key_exists($key, $this->earliestDays)) {
            $this->earliestDays[$key] = $this->service->earliestDay($run);
        }
        return $this->earliestDays[$key];
    }

    private static function isVisitsLogEnabled(int $idSite): bool
    {
        return Manager::getInstance()->isPluginActivated('Live') && Live::isVisitorLogEnabled($idSite);
    }
}
