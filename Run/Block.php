<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Run;

use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\Hit;

/**
 * What the search found in the next visits of a run.
 */
class Block
{
    /** @var array<int, Hit[]> by idvisit, in the order of the visits */
    public $hits = [];
    /** @var int */
    public $visitsChecked = 0;
    /** @var string */
    public $cursorTime;
    /** @var int */
    public $cursorIdVisit;
    /** @var bool no visits are left after this block */
    public $isLast = true;
}
