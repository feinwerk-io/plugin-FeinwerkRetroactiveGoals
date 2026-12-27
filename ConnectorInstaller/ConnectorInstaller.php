<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\ConnectorInstaller;

use Piwik\Cache;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Exception\FailedCopyException;
use Piwik\Filesystem;
use Piwik\Piwik;
use Piwik\Plugin\Dependency;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Plugin\MetadataLoader;
use Piwik\Plugins\CorePluginsAdmin\PluginInstaller;
use Piwik\SettingsPiwik;
use Piwik\Translation\Translator;

/**
 * Feinwerk kit: a small installer for the Feinwerk Marketplace Connector in every Feinwerk plugin.
 *
 * One Administration entry for super users while the connector is not active; one click installs it through Matomo's own
 * Marketplace installer (the path of the Install button of Matomo's Marketplace) and activates it, after Matomo's
 * password check. Only Matomo APIs and the plugin name: never the connector's classes (it is absent or switched off when
 * this shows). Not a promotion: `promotions = 0` does not hide it; `connector_installer = 0` in the plugin's section or
 * in [FeinwerkMarketplaceConnector] does.
 */
final class ConnectorInstaller
{
    public const CONNECTOR = 'FeinwerkMarketplaceConnector';
    public const PLUGIN = 'FeinwerkRetroactiveGoals';
    public const SWITCH = 'connector_installer';
    public const NONCE = 'FeinwerkRetroactiveGoals.connectorInstaller';
    /** the connector needs PHP 8.1 (its plugin.json) */
    public const PHP_FLOOR = '8.1.0';
    /** where the super user lands after the click: the connector's Discover tab (Connect, "Show Feinwerk plugins") */
    public const CONNECTOR_URL = 'index.php?module=FeinwerkMarketplaceConnector&action=index';
    /** this plugin's installer page, also the target of the connector tip where the page is offered */
    public const PAGE_URL = 'index.php?module=FeinwerkRetroactiveGoals&action=connectorInstaller';
    /** where the page sends a super user when it has nothing to offer (switched off) */
    public const ADMIN_HOME_URL = 'index.php?module=CoreAdminHome&action=home';
    /** activation where plugin administration is switched off (an identifier admins type, not a translation) */
    public const CONSOLE_COMMAND = './console plugin:activate FeinwerkMarketplaceConnector';
    /** one entry across all Feinwerk plugins: the first that builds the menu claims it */
    public const CLAIM = 'fwconnector.installer.claimed';
    /** environment() once per request (the menu hook runs on every admin page) */
    public const ENV_CACHE = 'fwconnector.installer.env.FeinwerkRetroactiveGoals';

    public const HIDDEN = 'hidden';
    public const INSTALL = 'install';
    public const ACTIVATE = 'activate';
    public const CONSOLE = 'console';
    public const MANUAL = 'manual';
    public const PHP = 'php';
    public const WORDPRESS = 'wordpress';

    /**
     * What the page offers. Pure.
     *
     * - hidden: no super user, switched off, or the connector is active;
     * - wordpress: Matomo for WordPress (the connector installs there as a WordPress plugin, never inside Matomo);
     * - php: PHP below the connector's floor;
     * - activate: its files are there (also a link or a git checkout) and fit this Matomo and PHP, plugin
     *   administration allowed (files that do not fit count as missing: the install below updates them, as Matomo's
     *   own plugin list offers no Activate for them either);
     * - console: such files are there, plugin administration switched off (activate on the command line);
     * - install: Matomo would offer its own one-click install (plugin administration, Marketplace, internet features,
     *   automatic updates possible: the same rule as the Install button of Matomo's Marketplace);
     * - manual: everything else, with instructions instead of a button.
     *
     * @param array{superUser: bool, enabled: bool, active: bool, present: bool, wordpress: bool, phpOk: bool,
     *              pluginsAdmin: bool, marketplace: bool, internet: bool, autoUpdate: bool} $env
     */
    public static function decide(array $env): string
    {
        if (!$env['superUser'] || !$env['enabled'] || $env['active']) {
            return self::HIDDEN;
        }
        if ($env['wordpress']) {
            return self::WORDPRESS;
        }
        if (!$env['phpOk']) {
            return self::PHP;
        }
        if (self::usableFiles($env)) {
            return $env['pluginsAdmin'] ? self::ACTIVATE : self::CONSOLE;
        }

        return $env['pluginsAdmin'] && $env['marketplace'] && $env['internet'] && $env['autoUpdate']
            ? self::INSTALL
            : self::MANUAL;
    }

    /**
     * Where both actions send the super user instead of showing the page: the connector's own pages once it is active,
     * Matomo's admin home when the installer is switched off; null when the page has something to offer. Pure.
     *
     * @param array<string, bool> $env
     */
    public static function redirectFor(array $env): ?string
    {
        if (self::decide($env) !== self::HIDDEN) {
            return null;
        }

        return $env['active'] ? self::CONNECTOR_URL : self::ADMIN_HOME_URL;
    }

    /**
     * Whether the connector's files are there and fit this Matomo and PHP (its plugin.json requirements); only then
     * can it simply be activated. Pure.
     *
     * @param array<string, bool> $env
     */
    public static function usableFiles(array $env): bool
    {
        return $env['present'] && ($env['compatible'] ?? true);
    }

    /**
     * Whether a folder holds the connector: its plugin.json and its main file. Without the main file Matomo would activate an
     * empty plugin in its place.
     */
    public static function filesPresent(string $folder): bool
    {
        return is_file($folder . '/plugin.json') && is_file($folder . '/' . self::CONNECTOR . '.php');
    }

    /**
     * Removes what an installation left that stopped while Matomo copied the files (disk full): half a connector, once
     * activated, can stop every page of Matomo. Matomo empties the folder before it copies, so what lies in it comes from this
     * attempt, or is an old file that Matomo meant to replace and could not delete. A linked folder leads to another place,
     * so nothing is deleted there. Nothing either while another installation runs: it has emptied the folder, which stopped
     * this one, and the files are its own. Never throws.
     *
     * @param array{partial: bool} $result of run()
     * @param string|null $folder null: where Matomo's installer puts the connector
     * @param string|null $downloads null: where Matomo's installer unpacks
     */
    public static function removeLeftovers(array $result, ?string $folder = null, ?string $downloads = null): void
    {
        if (!$result['partial']) {
            return;
        }
        try {
            $folder = $folder ?? (empty($GLOBALS['MATOMO_PLUGIN_COPY_DIR']) ? PluginManager::getPluginsDirectory() : $GLOBALS['MATOMO_PLUGIN_COPY_DIR'])
                . self::CONNECTOR;
            $downloads = $downloads ?? StaticContainer::get('path.tmp') . PluginInstaller::PATH_TO_DOWNLOAD;
            if (!is_link($folder) && !self::anotherInstallationRuns($downloads)) {
                Filesystem::unlinkRecursive($folder, true);
            }
        } catch (\Throwable $e) {
            // the files stay: leftHalfInstalled() then offers the installation again
        }
    }

    /**
     * Whether somebody else is installing the connector right now, on this page or in Matomo's Marketplace. Matomo unpacks each
     * installation into a folder of its own and deletes that at the end, also after a failure: this attempt's is gone by
     * now. One older than ten minutes is the rest of a request that was killed.
     */
    private static function anotherInstallationRuns(string $downloads): bool
    {
        foreach (is_dir($downloads) ? scandir($downloads) ?: [] : [] as $entry) {
            $unpacked = $downloads . $entry;
            if ($entry === '.' || $entry === '..' || !is_dir($unpacked . '/' . self::CONNECTOR)) {
                continue;
            }
            $since = @filemtime($unpacked);
            // false: deleted this very moment, so that installation has just ended and its connector is complete
            if ($since === false || $since > time() - 600) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether half a connector is still there after removeLeftovers() (a linked folder, missing rights). Then only installing
     * again helps, never an activation. Pure.
     *
     * @param array{failed: string, partial: bool} $result of run()
     * @param array<string, bool> $env read after the attempt
     * @param bool $again the click was already a repetition for half a connector: it stays one until an installation succeeds
     */
    public static function leftHalfInstalled(array $result, array $env, bool $again = false): bool
    {
        return $result['failed'] === 'install' && ($result['partial'] || $again) && self::usableFiles($env);
    }

    /**
     * The same situation with files that cannot simply be activated, so that the page offers the installation. Pure.
     *
     * @param array<string, bool> $env
     * @return array<string, bool>
     */
    public static function withoutUsableFiles(array $env): array
    {
        return ['compatible' => false] + $env;
    }

    /**
     * One config section's switch, read like `promotions`: 0, off, no, false and an empty value switch it off.
     *
     * @param array<string, mixed> $section
     */
    public static function switchOnBy(array $section): bool
    {
        if (!array_key_exists(self::SWITCH, $section)) {
            return true;
        }
        $value = $section[self::SWITCH];

        return $value !== false && $value !== null
            && !in_array(strtolower(trim((string) $value)), ['0', '', 'off', 'no', 'false'], true);
    }

    /**
     * The current request's situation, computed once per request (Matomo's transient cache); never throws (on any
     * doubt: hidden). @return array<string, bool>
     */
    public static function environment(): array
    {
        try {
            $cache = Cache::getTransientCache();
            $cached = $cache->fetch(self::ENV_CACHE);
            if (is_array($cached)) {
                return $cached;
            }
            $env = self::readEnvironment();
            $cache->save(self::ENV_CACHE, $env);

            return $env;
        } catch (\Throwable $e) {
            return self::readEnvironment();
        }
    }

    /**
     * Drops the request's snapshot, so the next environment() reads the situation again: after an install attempt the
     * page and the admin menu built later in the same request show its outcome (after a failed activation: Activate, not
     * Install). Never throws.
     */
    public static function forgetEnvironment(): void
    {
        try {
            Cache::getTransientCache()->delete(self::ENV_CACHE);
        } catch (\Throwable $e) {
            // no cache (a script or a test): environment() reads anew anyway
        }
    }

    /** @return array<string, bool> */
    private static function readEnvironment(): array
    {
        $env = array_fill_keys(
            ['superUser', 'enabled', 'active', 'present', 'compatible', 'wordpress', 'phpOk', 'pluginsAdmin', 'marketplace',
             'internet', 'autoUpdate'],
            false
        );
        try {
            $env['superUser'] = Piwik::hasUserSuperUserAccess();
            if (!$env['superUser']) {
                return $env;
            }
            $config = Config::getInstance();
            $own = $config->{self::PLUGIN};
            $connector = $config->{self::CONNECTOR};
            $env['enabled'] = self::switchOnBy(is_array($own) ? $own : []) && self::switchOnBy(is_array($connector) ? $connector : []);
            $manager = PluginManager::getInstance();
            // activated in the config but not loaded (its requirements missing, e.g. an old connector after Matomo's
            // major update) counts as not active: the page offers the update
            $env['active'] = $manager->isPluginActivated(self::CONNECTOR) && $manager->isPluginLoaded(self::CONNECTOR);
            if ($env['active'] || !$env['enabled']) {
                return $env;
            }
            // the files decide (a link or a git checkout counts too), no directory scan
            $env['present'] = self::filesPresent(PluginManager::getPluginDirectory(self::CONNECTOR));
            $env['compatible'] = $env['present'] && self::requirementsMet();
            $env['wordpress'] = defined('ABSPATH') && function_exists('matomo_add_plugin');
            $env['phpOk'] = version_compare(PHP_VERSION, self::PHP_FLOOR, '>=');
            $env['pluginsAdmin'] = \Piwik\Plugins\CorePluginsAdmin\CorePluginsAdmin::isPluginsAdminEnabled();
            $env['marketplace'] = class_exists('Piwik\\Plugins\\Marketplace\\Marketplace')
                && \Piwik\Plugins\Marketplace\Marketplace::isMarketplaceEnabled();
            $env['internet'] = SettingsPiwik::isInternetEnabled();
            $env['autoUpdate'] = SettingsPiwik::isAutoUpdatePossible();
        } catch (\Throwable $e) {
            $env['superUser'] = false;
        }

        return $env;
    }

    /**
     * Claims the menu entry for this request: true when it was free or is already this plugin's, false when another
     * Feinwerk plugin shows it.
     *
     * @param \Matomo\Cache\Cache|null $cache Matomo's transient cache (null: the request's)
     */
    public static function claim(string $plugin = self::PLUGIN, $cache = null): bool
    {
        try {
            $cache = $cache ?? Cache::getTransientCache();
            $owner = $cache->fetch(self::CLAIM);
            if ($owner === false || $owner === null || $owner === '') {
                $cache->save(self::CLAIM, $plugin);

                return true;
            }

            return $owner === $plugin;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * The click: installs the connector when its files are missing, then activates it. Never throws; a failure comes back
     * with Matomo's message (as HTML only where Matomo's exception says so, as its own Marketplace does) and the step that
     * failed: after 'install' the page also shows the way by hand. 'partial': the installation stopped while Matomo copied
     * the files (removeLeftovers()).
     *
     * @param callable(): void $install  Matomo's Marketplace installer for the connector
     * @param callable(): void $activate Matomo's plugin manager
     * @return array{ok: bool, message: string, html: bool, failed: string, partial: bool} failed: 'install', 'activate' or ''
     */
    public static function run(bool $present, callable $install, callable $activate): array
    {
        $step = $present ? 'activate' : 'install';
        try {
            if (!$present) {
                $install();
                $step = 'activate';
            }
            $activate();

            return ['ok' => true, 'message' => '', 'html' => false, 'failed' => '', 'partial' => false];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
                'html' => method_exists($e, 'isHtmlMessage') && (bool) $e->isHtmlMessage(),
                'failed' => $step,
                'partial' => $step === 'install' && $e instanceof FailedCopyException,
            ];
        }
    }

    /**
     * Whether the connector's plugin.json requirements (Matomo, PHP) are met here; on any doubt (an unreadable
     * plugin.json) no: the page then offers the install, which replaces the files, never an activation that would
     * fail on the same file.
     */
    private static function requirementsMet(): bool
    {
        try {
            $info = (new MetadataLoader(self::CONNECTOR))->load();
            $require = is_array($info['require'] ?? null) ? $info['require'] : [];

            return (new Dependency())->getMissingDependencies($require) === [];
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The user's interface language for the page's <html lang> and piwik.language ('' when unknown). */
    public static function pageLanguage(): string
    {
        try {
            return (string) StaticContainer::get(Translator::class)->getCurrentLanguage();
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** The connector on plugins.matomo.org and as a ZIP from the Feinwerk store, for the manual way. @return array<string, string> */
    public static function manualLinks(): array
    {
        $campaign = 'mtm_campaign=connector-installer&mtm_source=' . self::PLUGIN;

        return [
            'marketplace' => 'https://plugins.matomo.org/' . self::CONNECTOR . '?' . $campaign,
            'download' => 'https://plugins.feinwerk.io/connector/download?' . $campaign,
        ];
    }

    /** Matomo Analytics, Marketplace in WordPress ('' outside WordPress). */
    public static function wordpressUrl(): string
    {
        return function_exists('admin_url') ? (string) admin_url('admin.php?page=matomo-marketplace&tab=install') : '';
    }
}
