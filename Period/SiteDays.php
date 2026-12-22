<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Period;

use Piwik\Date;

/**
 * Converts between the days of a website's reports (its time zone) and the UTC times of the raw data.
 */
class SiteDays
{
    /** @var string */
    private $timezone;
    /** @var array{string, string, string}|null day, first moment, first moment of the next day of the last lookup */
    private $last;

    public function __construct(string $timezone)
    {
        $this->timezone = $timezone;
    }

    public function timezone(): string
    {
        return $this->timezone;
    }

    /**
     * @param string $day YYYY-MM-DD
     * @return string UTC, YYYY-MM-DD HH:MM:SS
     */
    public function startOf(string $day): string
    {
        return Date::factory($day)->setTimezone($this->timezone)->getDatetime();
    }

    public function endOf(string $day): string
    {
        return $this->startOf(self::next($day));
    }

    /**
     * @param string $utc YYYY-MM-DD HH:MM:SS
     * @return string YYYY-MM-DD
     */
    public function dayOf(string $utc): string
    {
        if ($this->last === null || $utc < $this->last[1] || $utc >= $this->last[2]) {
            $day = gmdate('Y-m-d', Date::adjustForTimezone((int) strtotime($utc . ' UTC'), $this->timezone));
            $this->last = [$day, $this->startOf($day), $this->endOf($day)];
        }
        return $this->last[0];
    }

    public function today(): string
    {
        return $this->dayOf(Date::now()->getDatetime());
    }

    public static function next(string $day): string
    {
        return gmdate('Y-m-d', (int) strtotime($day . ' 12:00:00 UTC') + 86400);
    }

    public static function previous(string $day): string
    {
        return gmdate('Y-m-d', (int) strtotime($day . ' 12:00:00 UTC') - 86400);
    }
}
