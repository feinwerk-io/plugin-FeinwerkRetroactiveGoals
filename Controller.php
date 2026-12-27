<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals;

use Piwik\API\Request;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Nonce;
use Piwik\Piwik;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Plugins\FeinwerkRetroactiveGoals\ConnectorInstaller\ConnectorInstaller;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Feedback\PluginFeedback;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Promo\PromoLine;
use Piwik\Plugins\LanguagesManager\LanguagesManager;
use Piwik\Site;
use Piwik\Url;
use Piwik\View;

class Controller extends \Piwik\Plugin\Controller
{
    /**
     * The page beside Matomo's "Goals" in the administration of a website.
     */
    public function index(): string
    {
        Piwik::checkUserHasWriteAccess($this->idSite);
        $idSite = (int) $this->idSite;

        $view = new View('@FeinwerkRetroactiveGoals/index');
        $this->setGeneralVariablesView($view);
        $view->props = [
            'id-site' => $idSite,
            'initial-goal' => Common::getRequestVar('idGoal', 0, 'int'),
            'starts-preview' => Common::getRequestVar('startPreview', 0, 'int') === 1,
            'goals' => self::api('getGoals', $idSite),
            'period' => self::api('getAvailablePeriod', $idSite),
            'initial-runs' => self::api('getRuns', $idSite),
            'is-admin' => Piwik::isUserHasAdminAccess($idSite),
            'feedback' => self::feedback(),
            'currency' => Site::getCurrencyFor($idSite),
            'language' => LanguagesManager::getLanguageCodeForCurrentUser(),
        ];
        $view->promoLine = self::promoLine($idSite);
        return $view->render();
    }

    /**
     * Kit: the Feinwerk Connector installer page (ConnectorInstaller/ConnectorInstaller.php). Super users only.
     */
    public function connectorInstaller()
    {
        Piwik::checkUserHasSuperUserAccess();
        $env = ConnectorInstaller::environment();
        $redirect = ConnectorInstaller::redirectFor($env);
        if ($redirect !== null) {
            Url::redirectToUrl($redirect);

            return '';
        }

        return $this->renderConnectorInstaller($env, null);
    }

    /**
     * Kit: the click. Matomo's password check first (it comes back here by GET with these parameters), then the nonce
     * (verified and discarded, as Matomo's own install action does), then install when the files are missing, and
     * activate. Success: on to the connector; any failure: back on the page with Matomo's reason.
     */
    public function connectorInstallerRun()
    {
        Piwik::checkUserHasSuperUserAccess();
        $env = ConnectorInstaller::environment();
        $redirect = ConnectorInstaller::redirectFor($env);
        if ($redirect !== null) {
            // active: the connector; switched off: admin home (never the page's "open the connector" fallback)
            Url::redirectToUrl($redirect);

            return '';
        }
        // "try again" after an installation that stopped halfway: install, do not activate the files it left. Every other
        // click decides by the files, so it activates a connector that was put there by hand in the meantime
        $install = Common::getRequestVar('install', 0, 'int') === 1;
        if ($install) {
            $env = ConnectorInstaller::withoutUsableFiles($env);
        }
        $state = ConnectorInstaller::decide($env);
        if ($state !== ConnectorInstaller::INSTALL && $state !== ConnectorInstaller::ACTIVATE) {
            return $this->renderConnectorInstaller($env, null);
        }

        $nonce = Common::getRequestVar('nonce', '', 'string');
        $retry = Common::getRequestVar('retry', 0, 'int') === 1;
        $verified = StaticContainer::get(\Piwik\Plugins\Login\PasswordVerifier::class)->requirePasswordVerifiedRecently([
            'module' => ConnectorInstaller::PLUGIN,
            'action' => 'connectorInstallerRun',
            'nonce' => $nonce,
            'retry' => $retry ? 1 : 0,
            'install' => $install ? 1 : 0,
        ]);
        if (!$verified) {
            // Matomo is sending the user to its password page (it returns only when its redirect is off)
            return '';
        }

        $nonceError = Nonce::verifyNonceWithErrorMessage(ConnectorInstaller::NONCE, $nonce);
        if ($nonceError !== '') {
            // An expired nonce or Matomo's referrer check (seen right after its password step, e.g. after an SSO login):
            // nothing is installed, the page comes back with a fresh button and a short note. A second failure in a row
            // has a lasting cause (proxy, trusted host, origin): then Matomo's own reason, which may hold its FAQ link.
            return $retry
                ? $this->renderConnectorInstaller($env, ['ok' => false, 'message' => $nonceError, 'html' => true], false, $install)
                : $this->renderConnectorInstaller($env, null, true, $install);
        }
        $turn = ConnectorInstaller::claimTurn();
        if ($turn === ConnectorInstaller::BUSY) {
            // the other installation takes longer than a click may wait: nothing is done, the button stays
            $anew = ConnectorInstaller::withoutUsableFiles($env);

            return $this->renderConnectorInstaller(ConnectorInstaller::decide($anew) === ConnectorInstaller::INSTALL ? $anew : $env, null, false, $install, true);
        }
        try {
            Nonce::discardNonce(ConnectorInstaller::NONCE);
            if ($turn === ConnectorInstaller::DONE) {
                ConnectorInstaller::endTurn();
                Url::redirectToUrl(ConnectorInstaller::CONNECTOR_URL);

                return '';
            }

            return $this->installConnector($install);
        } finally {
            ConnectorInstaller::endTurn();
        }
    }

    /**
     * Kit: the click's work, while no other click installs.
     *
     * @param bool $install install, also when files are there
     */
    private function installConnector(bool $install): string
    {
        // another click may have installed the connector, or removed half of one, while this one waited for its turn
        ConnectorInstaller::forgetEnvironment();
        $env = ConnectorInstaller::environment();
        $step = ConnectorInstaller::step($env, $install);
        if ($step !== ConnectorInstaller::INSTALL && $step !== ConnectorInstaller::ACTIVATE) {
            return $this->renderConnectorInstaller($env, null, false, false, $step === ConnectorInstaller::BUSY);
        }
        $result = ConnectorInstaller::run(
            $step === ConnectorInstaller::ACTIVATE,
            static function (): void {
                ConnectorInstaller::pluginInstaller()->installOrUpdatePluginFromMarketplace(ConnectorInstaller::CONNECTOR);
            },
            static function (): void {
                PluginManager::getInstance()->activatePlugin(ConnectorInstaller::CONNECTOR);
            }
        );
        if ($result['ok']) {
            // the redirect ends the request
            ConnectorInstaller::endTurn();
            Url::redirectToUrl(ConnectorInstaller::CONNECTOR_URL);
        }

        ConnectorInstaller::removeLeftovers($result);
        // the snapshot is from before the click: read the situation the attempt left (downloaded but not activated)
        ConnectorInstaller::forgetEnvironment();
        $env = ConnectorInstaller::environment();
        $install = ConnectorInstaller::leftHalfInstalled($result, $env);

        return $this->renderConnectorInstaller($install ? ConnectorInstaller::withoutUsableFiles($env) : $env, $result, false, $install);
    }

    /**
     * @param array<string, bool> $env
     * @param array{ok: bool, message: string, html: bool, failed?: string}|null $result
     * @param bool $clickAgain the nonce no longer matched: a fresh button and a short note
     * @param bool $install the next click installs, also when files are there
     * @param bool $busy another click's installation still runs
     */
    private function renderConnectorInstaller(array $env, ?array $result, bool $clickAgain = false, bool $install = false, bool $busy = false): string
    {
        $view = new View('@FeinwerkRetroactiveGoals/connectorInstaller');
        // an admin page without a website: setGeneralVariablesView() needs idSite (the menu entry is reached from
        // admin pages without one); the admin variables also send X-Frame-Options as enable_framed_settings says
        $this->setBasicVariablesView($view);
        \Piwik\Plugin\ControllerAdmin::setBasicVariablesAdminView($view);
        $state = ConnectorInstaller::decide($env);
        $view->installerState = $state;
        $view->installerError = $result !== null && !$result['ok'] ? $result : null;
        $view->installerNonce = $state === ConnectorInstaller::INSTALL || $state === ConnectorInstaller::ACTIVATE
            ? Nonce::getNonce(ConnectorInstaller::NONCE)
            : '';
        $view->installerLinks = ConnectorInstaller::manualLinks();
        $view->installerWordPressUrl = ConnectorInstaller::wordpressUrl();
        $view->installerConnectorUrl = ConnectorInstaller::CONNECTOR_URL;
        $view->installerPhpFloor = ConnectorInstaller::PHP_FLOOR;
        $view->installerPluginsAdmin = $env['pluginsAdmin'];
        $view->installerConsoleCommand = ConnectorInstaller::CONSOLE_COMMAND;
        $view->installerClickAgain = $clickAgain;
        $view->installerBusy = $busy;
        $view->installerInstallAnyway = $install;
        // <html lang> and piwik.language: setBasicVariablesView() does not set them on this page
        $view->language = ConnectorInstaller::pageLanguage();

        return $view->render();
    }

    /**
     * The question under the page. A failure here never breaks the page.
     *
     * @return array{enabled: bool, supportUrl: string, version: string}
     */
    private static function feedback(): array
    {
        try {
            return [
                'enabled' => PluginFeedback::enabled(),
                'supportUrl' => PluginFeedback::supportUrl(LanguagesManager::getLanguageCodeForCurrentUser()),
                'version' => (string) PluginManager::getInstance()->getLoadedPlugin(PluginFeedback::PLUGIN)->getVersion(),
            ];
        } catch (\Throwable $e) {
            return ['enabled' => false, 'supportUrl' => '', 'version' => ''];
        }
    }

    /**
     * The tip line under the page, '' where it is not shown. A failure here never breaks the page.
     */
    private static function promoLine(int $idSite): string
    {
        try {
            if (PromoLine::isEmbedded(Piwik::getModule(), Common::getRequestVar('disableLink', 0, 'int'))) {
                return '';
            }
            $promo = PromoLine::current($idSite);

            return $promo === null ? '' : PromoLine::render($promo);
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function api(string $method, int $idSite): array
    {
        return Request::processRequest('FeinwerkRetroactiveGoals.' . $method, ['idSite' => $idSite, 'filter_limit' => -1], []);
    }
}
