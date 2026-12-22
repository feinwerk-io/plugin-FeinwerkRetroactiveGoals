<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Period;

/**
 * How far back reports may be processed again without losing numbers.
 *
 * Matomo counts the unique visitors of a week and a month from the raw data each time it processes them. If a part of
 * the month's visits is already deleted, processing it again would lower that number for good.
 */
class EarliestDay
{
    /**
     * The first day whose week and month both start on or after the first day with complete raw data.
     *
     * @param string $firstCompleteDay YYYY-MM-DD
     * @return string YYYY-MM-DD
     */
    public static function startOfWholePeriods(string $firstCompleteDay): string
    {
        $complete = new \DateTimeImmutable($firstCompleteDay, new \DateTimeZone('UTC'));
        $month = $complete->format('j') === '1' ? $complete : $complete->modify('first day of next month');
        $week = $month->modify('monday this week');

        return ($week < $complete ? $week->modify('+7 days') : $month)->format('Y-m-d');
    }
}
