<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Run;

use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\LogReader;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\PatternMatcher;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\VisitMatcher;

/**
 * Searches a run's visits block by block for missing conversions, the latest visits first. Only reads.
 *
 * The order matters while conversions are added: if the work stops halfway, a goal that has conversions until today is
 * incomplete in the past, instead of looking as if it had stopped working.
 */
class Scanner
{
    public const VISITS_PER_BLOCK = 500;
    /** visits of bots can have thousands of actions, which all are in memory at the same time */
    private const ACTIONS_PER_BLOCK = 20000;
    private const REMEMBERED_ACTIONS = 100000;

    /** @var LogReader */
    private $logs;
    /** @var PatternMatcher */
    private $pattern;
    /** @var int */
    private $visitsPerBlock;
    /** @var int */
    private $actionsPerBlock;
    /** @var string goal the remembered results belong to */
    private $rememberedFor = '';
    /** @var array<int, bool> whether a log_action entry matches the goal */
    private $matches = [];

    public function __construct(
        LogReader $logs,
        PatternMatcher $pattern,
        int $visitsPerBlock = self::VISITS_PER_BLOCK,
        int $actionsPerBlock = self::ACTIONS_PER_BLOCK
    ) {
        $this->logs = $logs;
        $this->pattern = $pattern;
        $this->visitsPerBlock = $visitsPerBlock;
        $this->actionsPerBlock = $actionsPerBlock;
    }

    public function next(Run $run): Block
    {
        $block = new Block();
        $block->cursorTime = $run->cursorTime;
        $block->cursorIdVisit = $run->cursorIdVisit;

        $visits = $this->logs->getVisits(
            $run->idSite,
            $run->tsFrom,
            $run->cursorTime,
            $run->cursorIdVisit,
            $this->visitsPerBlock
        );
        if (!$visits) {
            return $block;
        }

        $found = count($visits);
        $visits = $this->withinLimit($visits);
        $last = end($visits);
        $block->cursorTime = $last['visit_last_action_time'];
        $block->cursorIdVisit = (int) $last['idvisit'];
        $block->visitsChecked = count($visits);
        $block->isLast = $found < $this->visitsPerBlock && count($visits) === $found;

        $idVisits = array_map('intval', array_column($visits, 'idvisit'));
        $actions = $this->logs->getActions($idVisits);
        $conversions = $this->logs->getConversions($run->idGoal, $idVisits);
        $this->compareNewActions($run, $actions);

        $matcher = new VisitMatcher($run->goal, function (int $idAction): bool {
            return $this->matches[$idAction] ?? false;
        });
        foreach ($idVisits as $idVisit) {
            $hits = $matcher->match($actions[$idVisit] ?? [], $conversions[$idVisit] ?? [], $run->tsFrom, $run->tsTo);
            if ($hits) {
                $block->hits[$idVisit] = $hits;
            }
        }
        return $block;
    }

    /**
     * @param array[] $visits
     * @return array[] the first ones, at least one, as many as can be read at once
     */
    private function withinLimit(array $visits): array
    {
        $actions = $this->logs->countActions(array_map('intval', array_column($visits, 'idvisit')));
        $sum = 0;
        foreach ($visits as $i => $visit) {
            $sum += $actions[(int) $visit['idvisit']] ?? 0;
            if ($i > 0 && $sum > $this->actionsPerBlock) {
                return array_slice($visits, 0, $i);
            }
        }
        return $visits;
    }

    /**
     * Compares every page, title or event name with the pattern once, not once per action.
     */
    private function compareNewActions(Run $run, array $actionsByVisit): void
    {
        $goal = $run->goal->toJson();
        if ($this->rememberedFor !== $goal || count($this->matches) > self::REMEMBERED_ACTIONS) {
            $this->rememberedFor = $goal;
            $this->matches = [0 => $this->pattern->matches($run->goal, '')];
        }

        $column = VisitMatcher::columnToMatch($run->goal);
        $new = [];
        foreach ($actionsByVisit as $actions) {
            foreach ($actions as $action) {
                $idAction = (int) $action[$column];
                if (!isset($this->matches[$idAction])) {
                    $new[$idAction] = $idAction;
                }
            }
        }
        foreach (array_chunk($new, 1000) as $chunk) {
            foreach ($this->logs->getActionNames($chunk) as $idAction => $name) {
                $this->matches[$idAction] = $this->pattern->matches($run->goal, $name);
            }
        }
    }
}
