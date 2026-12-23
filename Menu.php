<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals;

use Piwik\Common;
use Piwik\Menu\MenuAdmin;
use Piwik\Piwik;
use Piwik\Plugins\FeinwerkRetroactiveGoals\ConnectorInstaller\ConnectorInstaller;
use Piwik\Plugins\UsersManager\UserPreferences;

class Menu extends \Piwik\Plugin\Menu
{
    public function configureAdminMenu(MenuAdmin $menu)
    {
        $this->addConnectorInstaller($menu);

        $idSite = Common::getRequestVar('idSite', (new UserPreferences())->getDefaultWebsiteId(), 'int');
        if ($idSite > 0 && Piwik::isUserHasWriteAccess($idSite)) {
            // next to Matomo's "Goals" (40 in Matomo 5.0), before "Custom Dimensions" (41); newer versions take whole numbers only
            // Matomo's menu keeps the parameters of the open page: the entry must not start the preview of a link again
            $menu->addMeasurableItem('FeinwerkRetroactiveGoals_PluginName', $this->urlForAction('index', ['idSite' => $idSite, 'startPreview' => null]), 40);
        }
    }

    /**
     * Kit: "Feinwerk Plugins" > "Feinwerk Connector installieren" (or "aktivieren") for super users while the connector
     * is not active, once across all Feinwerk plugins (ConnectorInstaller::claim()). The connector's own entries take the
     * same section once it is active. Never breaks the menu.
     */
    private function addConnectorInstaller(MenuAdmin $menu): void
    {
        try {
            $env = ConnectorInstaller::environment();
            if (ConnectorInstaller::decide($env) === ConnectorInstaller::HIDDEN || !ConnectorInstaller::claim()) {
                return;
            }
            // the icon of the connector's own section. Matomo applies a section icon only when the section itself is
            // added as an entry (as PrivacyManager does): without it the left menu shows its default arrow.
            $menu->registerMenuIcon('FeinwerkRetroactiveGoals_ConnectorInstallerSection', 'icon-marketplace');
            $menu->addItem('FeinwerkRetroactiveGoals_ConnectorInstallerSection', null, [], 1);
            $menu->addItem(
                'FeinwerkRetroactiveGoals_ConnectorInstallerSection',
                ConnectorInstaller::usableFiles($env)
                    ? 'FeinwerkRetroactiveGoals_ConnectorInstallerMenuActivate'
                    : 'FeinwerkRetroactiveGoals_ConnectorInstallerMenu',
                $this->urlForAction('connectorInstaller'),
                1
            );
        } catch (\Throwable $e) {
            // an installer entry never breaks Matomo's menu
        }
    }
}
