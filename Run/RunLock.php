<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Run;

use Piwik\Common;
use Piwik\Config;
use Piwik\Db;

/**
 * Only one process at a time works on the runs of a website: an open page, the hourly task or the console.
 */
class RunLock
{
    /**
     * @return bool false if another process holds the lock
     */
    public function acquire(int $idSite): bool
    {
        return (bool) Db::getDbLock(self::name($idSite), 1);
    }

    public function release(int $idSite): void
    {
        Db::releaseDbLock(self::name($idSite));
    }

    /**
     * MySQL shares lock names between all databases of a server, so the name carries the instance.
     */
    private static function name(int $idSite): string
    {
        $instance = (Config::getInstance()->database['dbname'] ?? '') . '/' . Common::prefixTable('');
        return 'fw_retroactivegoals_' . substr(md5($instance), 0, 16) . '_' . $idSite;
    }
}
