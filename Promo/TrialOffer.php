<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Promo;

use Piwik\Plugin\Manager as PluginManager;

/**
 * The free trial in the notes on paid plugins: "Try it free for 30 days, no payment details needed" with the price small
 * beside it (language key PremiumTrial, the number of days always from the store). Only a super user can start a trial, in
 * Matomo: a note that links to the store page instead (an admin of a website) says that the super user can (PremiumTrialAdmin).
 *
 * Only the Feinwerk Connector knows whether this Matomo can start a trial of a plugin: its recommendations carry
 * `trialDays` (connector 5.16.0+; 0 when the plugin was bought or tested before). Without that number, so also with an
 * older connector, without one and in the built-in list, every note stays as it was. Runs on PHP 7.4 and Matomo 5.0 to 6.x.
 */
final class TrialOffer
{
    /** a longer "trial" is no trial: such a number is ignored */
    public const MAX_DAYS = 365;

    private const HELPER = 'Piwik\\Plugins\\FeinwerkMarketplaceConnector\\Promotions';

    /** entries asked of the connector: every paid plugin */
    private const ASK = 50;

    private const NONE = ['trialDays' => '', 'price' => '', 'installUrl' => ''];

    /**
     * The days of a trial as the templates take them: "30", or '' when there is none.
     *
     * @param mixed $days `trialDays` of a connector entry
     */
    public static function days($days): string
    {
        return is_int($days) && $days > 0 && $days <= self::MAX_DAYS ? (string) $days : '';
    }

    /**
     * The trial of one paid plugin for a note outside the recommendations (the Conversions API tip): the days, the price
     * and, for super users, the connector's window of the plugin, where the trial starts. All empty when this Matomo
     * cannot start one. From the connector's cached list, never a request, never throws.
     *
     * @param callable|null $isActive test seam: whether the connector is activated (default: Matomo's plugin manager)
     * @param string        $helper   test seam: the connector's helper class
     * @return array{trialDays: string, price: string, installUrl: string}
     */
    public static function of(string $slug, ?callable $isActive = null, string $helper = self::HELPER): array
    {
        try {
            $isActive = $isActive ?? static function (): bool {
                return PluginManager::getInstance()->isPluginActivated(PromoLine::CONNECTOR);
            };
            $recommendations = [$helper, 'paidPluginRecommendations'];
            if (!$isActive() || !class_exists($helper) || !is_callable($recommendations)) {
                return self::NONE;
            }
            foreach ((array) call_user_func($recommendations, self::ASK) as $plugin) {
                if (!is_array($plugin) || ($plugin['slug'] ?? null) !== $slug) {
                    continue;
                }
                $days = self::days($plugin['trialDays'] ?? 0);
                $url = is_string($plugin['installUrl'] ?? null) ? $plugin['installUrl'] : '';

                return $days === '' ? self::NONE : [
                    'trialDays' => $days,
                    'price' => is_string($plugin['price'] ?? null) ? trim($plugin['price']) : '',
                    'installUrl' => strpos($url, 'index.php?') === 0 ? $url : '',
                ];
            }

            return self::NONE;
        } catch (\Throwable $e) {
            return self::NONE;
        }
    }
}
