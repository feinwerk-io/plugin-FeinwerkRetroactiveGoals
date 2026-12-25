<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Run;

use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\GoalDefinition;

/**
 * One calculation for one goal and period: first a preview, then, if wanted, the added conversions and their undo.
 */
class Run
{
    /** begins the text of an error that is not one of the plugin's own messages */
    public const INTERNAL_ERROR = 'Internal error: ';

    public const PREVIEW = 'preview';
    public const PREVIEWED = 'previewed';
    public const ADDING = 'adding';
    public const RECALCULATING = 'recalculating';
    public const DONE = 'done';
    public const UNDOING = 'undoing';
    public const RECALCULATING_UNDO = 'recalculating_undo';
    public const UNDONE = 'undone';

    /** steps that need no decision */
    public const WORKING = [self::PREVIEW, self::ADDING, self::RECALCULATING, self::UNDOING, self::RECALCULATING_UNDO];

    /** @var int */
    public $id = 0;
    /** @var int */
    public $idSite;
    /** @var int */
    public $idGoal;
    /** @var GoalDefinition */
    public $goal;
    /** @var string time zone of the website when the run began; its days stay the same if the website gets another one */
    public $timezone;
    /** @var string first day, in that time zone */
    public $dateFrom;
    /** @var string last day, in that time zone */
    public $dateTo;
    /** @var string first moment, UTC */
    public $tsFrom;
    /** @var string first moment after the period, UTC */
    public $tsTo;
    /** @var string */
    public $status = self::PREVIEW;
    /** @var string last action of the visit checked last, UTC; after the search the day handled last, at midnight */
    public $cursorTime;
    /** @var int the visit checked last */
    public $cursorIdVisit = 0;
    /** @var int */
    public $visitsTotal = 0;
    /** @var int */
    public $visitsChecked = 0;
    /** @var Summary */
    public $summary;
    /** @var string */
    public $login;
    /** @var string */
    public $created;
    /** @var string|null */
    public $added;
    /** @var string|null */
    public $undone;
    /** @var string|null why the current step stopped; it is tried again */
    public $error;
    /** @var bool whether the plugin with the fast copy of the raw data was told of every visit this run has changed */
    public $namesVisits = true;

    /**
     * Visits are found by their last action. One that began in the period can end after it: a day later is included.
     */
    public function lastActionBefore(): string
    {
        return gmdate('Y-m-d H:i:s', (int) strtotime($this->tsTo . ' UTC') + 86400);
    }
}
