<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals;

use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Log\LoggerInterface;
use Piwik\Option;
use Piwik\Piwik;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\GoalDefinition;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\RunService;
use Piwik\Url;

/**
 * What the plugin adds to Matomo's own page of goals: a link per goal, and an offer after a goal was created.
 */
class GoalPage
{
    /** new goals by login: one option for all users, loaded with Matomo's other options, so a page needs no query for it */
    public const OPTION = 'fwRetroactiveGoals_NewGoals';
    private const OFFER_FOR_SECONDS = 120;

    /** Users with view access see the list too, but not the plugin's page. */
    public static function head(): string
    {
        if (!Piwik::isUserHasWriteAccess(Common::getRequestVar('idSite', 0, 'int'))) {
            return '';
        }
        return '<th class="fwrg-past">' . self::text('Past') . '</th>';
    }

    /**
     * Matomo compiles this as a Vue template: only numbers and own texts, nothing a user has written.
     */
    public static function cell(array $goal): string
    {
        if (!Piwik::isUserHasWriteAccess((int) $goal['idsite'])) {
            return '';
        }
        $reason = GoalDefinition::fromMatomo($goal)->unsupportedReason();
        if ($reason !== null) {
            $reason = Piwik::translate('FeinwerkRetroactiveGoals_NotPossible', Piwik::translate('FeinwerkRetroactiveGoals_Reason_' . $reason));
            return '<td><span title="' . Common::sanitizeInputValue($reason) . '">-</span></td>';
        }
        return '<td>' . self::link((int) $goal['idsite'], (int) $goal['idgoal'], 'ListLink') . '</td>';
    }

    /**
     * A goal was created in the browser: Matomo loads the page again, and the offer appears there. API requests cannot
     * write to the session, hence an option.
     */
    public static function rememberNewGoal(int $idSite, int $idGoal): void
    {
        if (Common::getRequestVar('force_api_session', 0, 'int')) {
            self::saveNewGoals([Piwik::getCurrentUserLogin() => [$idSite, $idGoal, Date::getNowTimestamp()]] + self::newGoals());
        }
    }

    /**
     * JavaScript for the page Matomo loads next. It runs after Matomo's own scripts: the page of goals drops
     * notifications of the server when it shows its own one about the saved goal.
     */
    public static function offerForNewGoal(): string
    {
        $goals = self::newGoals();
        $login = Piwik::getCurrentUserLogin();
        if (!isset($goals[$login])) {
            return '';
        }
        [$idSite, $idGoal] = $goals[$login];
        unset($goals[$login]);
        self::saveNewGoals($goals);
        if (!Piwik::isUserHasWriteAccess($idSite)) {
            return '';
        }

        try {
            $goal = \Piwik\Plugins\Goals\API::getInstance()->getGoal($idSite, $idGoal);
            if (!$goal || GoalDefinition::fromMatomo($goal)->unsupportedReason() !== null) {
                return '';
            }
            $period = StaticContainer::get(RunService::class)->getAvailablePeriod($idSite);
            if ($period['start_date'] === null || $period['start_date'] >= $period['end_date']) {
                return '';
            }
            $offer = json_encode([
                'message' => self::text('Offer') . ' ' . self::link($idSite, $idGoal, 'OfferLink'),
                'context' => 'info',
                'type' => 'persistent', // stays until it is closed, also when the reporting page loads its content
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
            return "window.addEventListener('load', function () { window.CoreHome.NotificationsStore.show($offer); });";
        } catch (\Throwable $e) {
            // Matomo's page must open; the plugin's own page in the administration does the same
            StaticContainer::get(LoggerInterface::class)->info('Feinwerk Retroactive Goals: no offer: {message}', ['message' => $e->getMessage()]);
            return '';
        }
    }

    /**
     * @return array<string, array{int, int, int}> website, goal and time by login, without those that are too old
     */
    private static function newGoals(): array
    {
        $goals = json_decode((string) Option::get(self::OPTION), true);

        return array_filter(is_array($goals) ? $goals : [], static function (array $goal): bool {
            return $goal[2] >= Date::getNowTimestamp() - self::OFFER_FOR_SECONDS;
        });
    }

    public static function saveNewGoals(array $goals): void
    {
        Option::set(self::OPTION, (string) json_encode((object) $goals), 1);
    }

    private static function link(int $idSite, int $idGoal, string $text): string
    {
        $url = 'index.php?' . Url::getQueryStringFromParameters([
            'module' => 'FeinwerkRetroactiveGoals', 'action' => 'index', 'idSite' => $idSite, 'period' => 'day', 'date' => 'yesterday', 'idGoal' => $idGoal,
            'startPreview' => 1,
        ]);
        return '<a href="' . Common::sanitizeInputValue($url) . '">' . self::text($text) . '</a>';
    }

    private static function text(string $key): string
    {
        return Common::sanitizeInputValue(Piwik::translate('FeinwerkRetroactiveGoals_' . $key));
    }
}
