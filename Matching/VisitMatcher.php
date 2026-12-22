<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Matching;

/**
 * Finds the conversions a visit would have had, by the rules of Matomo's tracker (Piwik\Tracker\GoalManager).
 */
class VisitMatcher
{
    // log_action.type of the action's URL
    private const TYPE_PAGE_URL = 1;
    private const TYPE_OUTLINK = 2;
    private const TYPE_DOWNLOAD = 3;

    private const MAX_BUSTER = 4294967295;

    /** @var GoalDefinition */
    private $goal;
    /** @var callable */
    private $matchesPattern;

    /**
     * @param callable $matchesPattern function (int $idAction): bool, whether the log_action entry matches the goal's
     *                                 pattern; 0 stands for an empty value
     */
    public function __construct(GoalDefinition $goal, callable $matchesPattern)
    {
        $this->goal = $goal;
        $this->matchesPattern = $matchesPattern;
    }

    /**
     * @param array $actions all actions of the visit in their order: rows of log_link_visit_action plus url_type, the
     *                       log_action.type of idaction_url
     * @param array $existing the visit's conversions of this goal: idlink_va, server_time, buster
     * @param string $from first moment that counts, UTC
     * @param string $to first moment that no longer counts, UTC
     * @return Hit[]
     */
    public function match(array $actions, array $existing, string $from, string $to): array
    {
        if (!$this->goal->allowMultiple && $existing) {
            return [];
        }

        $busters = array_fill_keys(array_map('intval', array_column($existing, 'buster')), true);
        $hits = [];
        $pageviews = 0;

        foreach ($actions as $action) {
            if (self::isPageview($action)) {
                $pageviews++;
            }
            if ($action['server_time'] < $from || $action['server_time'] >= $to) {
                continue;
            }
            $idAction = $this->idActionToMatch($action);
            if ($idAction === null || !($this->matchesPattern)($idAction) || self::hasConversion($action, $existing)) {
                continue;
            }

            $hit = new Hit();
            $hit->idLinkVa = (int) $action['idlink_va'];
            $hit->serverTime = $action['server_time'];
            $hit->idActionUrl = (int) $action['idaction_url'];
            $hit->revenue = $this->revenue($action);
            $hit->pageviewsBefore = $pageviews;
            $hit->buster = 0;
            $hits[] = $hit;

            if (!$this->goal->allowMultiple) {
                break;
            }
            $hit->buster = self::freeBuster($hit->idLinkVa, $busters);
            $busters[$hit->buster] = true;
        }

        return $hits;
    }

    /**
     * The column of log_link_visit_action with the value the goal looks at.
     */
    public static function columnToMatch(GoalDefinition $goal): string
    {
        switch ($goal->attribute) {
            case GoalDefinition::EVENT_CATEGORY:
                return 'idaction_event_category';
            case GoalDefinition::EVENT_ACTION:
                return 'idaction_event_action';
            case GoalDefinition::EVENT_NAME: // page titles and event names share a column
            case GoalDefinition::TITLE:
                return 'idaction_name';
        }
        return 'idaction_url';
    }

    /**
     * The log_action id of the value the goal looks at (0 = empty), or null if it is another kind of action.
     */
    private function idActionToMatch(array $action): ?int
    {
        $idAction = (int) $action[self::columnToMatch($this->goal)];
        if ($this->goal->isEvent()) {
            return self::isEvent($action) ? $idAction : null;
        }

        switch ($this->goal->attribute) {
            case GoalDefinition::URL:
            case GoalDefinition::TITLE:
                return self::isPageview($action) ? $idAction : null;
            case GoalDefinition::DOWNLOAD:
                return self::isLink($action, self::TYPE_DOWNLOAD) ? $idAction : null;
            case GoalDefinition::OUTLINK:
                return self::isLink($action, self::TYPE_OUTLINK) ? $idAction : null;
        }
        return null;
    }

    private static function isLink(array $action, int $type): bool
    {
        return !self::isEvent($action) && (int) $action['url_type'] === $type;
    }

    private static function isEvent(array $action): bool
    {
        return !empty($action['idaction_event_category']);
    }

    /**
     * Events and content carry the page's URL with a type of their own. A site search has no URL (NULL), a page view
     * without a valid URL has the id 0.
     */
    private static function isPageview(array $action): bool
    {
        if (self::isEvent($action) || !empty($action['idaction_content_name']) || $action['idaction_url'] === null) {
            return false;
        }
        return (int) $action['idaction_url'] === 0 || (int) $action['url_type'] === self::TYPE_PAGE_URL;
    }

    private static function hasConversion(array $action, array $existing): bool
    {
        foreach ($existing as $conversion) {
            $same = empty($conversion['idlink_va'])
                ? $conversion['server_time'] === $action['server_time']
                : (string) $conversion['idlink_va'] === (string) $action['idlink_va'];
            if ($same) {
                return true;
            }
        }
        return false;
    }

    private function revenue(array $action): float
    {
        if ($this->goal->isEvent() && $this->goal->eventValueAsRevenue && $action['custom_float'] !== null) {
            return (float) $action['custom_float'];
        }
        return $this->goal->revenue;
    }

    /**
     * The buster tells several conversions of one goal in one visit apart; 0 is reserved for goals that count once.
     */
    private static function freeBuster(int $idLinkVa, array $used): int
    {
        $buster = ($idLinkVa - 1) % self::MAX_BUSTER + 1;
        while (isset($used[$buster])) {
            $buster = $buster % self::MAX_BUSTER + 1;
        }
        return $buster;
    }
}
