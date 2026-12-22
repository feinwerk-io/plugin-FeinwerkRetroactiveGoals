<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Matching;

use Piwik\Tracker\GoalManager;

/**
 * Compares a value with a goal's pattern through the tracker's own code, so that earlier and new visits follow the
 * same rules (upper and lower case, encoded URLs, regular expressions).
 */
class PatternMatcher extends GoalManager
{
    public function matches(GoalDefinition $goal, string $value): bool
    {
        return (bool) $this->isUrlMatchingGoal($goal->toMatomo(), $goal->patternType, $value);
    }
}
