<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Fast;

/**
 * Leaves out most of the names that cannot match a goal's pattern, with LIKE in the question for them. It may let too many
 * through but must never miss one: Matomo's own code compares those that are left.
 */
class NameFilter
{
    /** what Matomo cuts off an address and keeps as log_action.url_prefix */
    private const PREFIXES = ['https://www.', 'http://www.', 'https://', 'http://'];

    /**
     * Matomo compares the pattern as it is written and URL-decoded, both after undoing HTML escaping.
     *
     * @return string[] values for LIKE, one of them has to match; none: every name has to be looked at
     */
    public static function patterns(string $patternType, string $pattern): array
    {
        if ($patternType !== 'contains' && $patternType !== 'exact') {
            return [];
        }
        $written = htmlspecialchars_decode($pattern, ENT_QUOTES);
        $likes = [];
        foreach ([$written, urldecode($written)] as $text) {
            $like = self::like(self::withoutPrefix($text));
            if ($like === null) {
                return [];
            }
            $likes[$like] = $like;
        }
        return array_values($likes);
    }

    /** The part of the pattern that has to be in the name, wherever in the address the pattern begins. */
    private static function withoutPrefix(string $text): string
    {
        $longest = 0;
        foreach (self::PREFIXES as $prefix) {
            if (stripos($prefix, $text) !== false) {
                return '';
            }
            for ($length = strlen($prefix); $length > $longest; $length--) {
                if (strncasecmp($text, substr($prefix, -$length), $length) === 0) {
                    $longest = $length;
                }
            }
        }
        return substr($text, $longest);
    }

    private static function like(string $text): ?string
    {
        // names can hold & < > " ' as HTML entities, and letters with an accent are compared in different ways
        $like = preg_replace('/[^\x20-\x7e]+|[&<>"\']+/', '%', addcslashes(strtolower($text), '\\%_'));

        return preg_match('/[a-z0-9]/', $like) ? '%' . $like . '%' : null;
    }
}
