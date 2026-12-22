<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Tracker;

use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\Tables;
use Piwik\Tracker\LogTable;

/**
 * Makes Matomo delete the plugin's record of an added conversion together with the visit (old raw data, privacy tools).
 */
class AddedConversion extends LogTable
{
    public function getName()
    {
        return Tables::CONVERSION;
    }

    public function getColumnToJoinOnIdVisit()
    {
        return 'idvisit';
    }

    public function getPrimaryKey()
    {
        return ['idvisit', 'idgoal', 'buster'];
    }
}
