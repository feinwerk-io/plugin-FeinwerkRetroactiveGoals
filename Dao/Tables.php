<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Dao;

use Piwik\Common;
use Piwik\Db;
use Piwik\DbHelper;

/**
 * The plugin's own tables.
 */
class Tables
{
    /** one row per run: a preview and what became of it */
    public const RUN = 'fw_retroactivegoals_run';
    /** one row per conversion a run added to log_conversion, with the same key */
    public const CONVERSION = 'fw_retroactivegoals_conversion';

    public static function install(): void
    {
        DbHelper::createTable(self::RUN, "
            `idrun` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `idsite` INT UNSIGNED NOT NULL,
            `idgoal` INT NOT NULL,
            `goal` TEXT NOT NULL,
            `timezone` VARCHAR(50) NOT NULL,
            `date_from` DATE NOT NULL,
            `date_to` DATE NOT NULL,
            `ts_from` DATETIME NOT NULL,
            `ts_to` DATETIME NOT NULL,
            `status` VARCHAR(20) NOT NULL,
            `cursor_time` DATETIME NOT NULL,
            `cursor_idvisit` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            `visits_total` INT UNSIGNED NOT NULL DEFAULT 0,
            `visits_checked` INT UNSIGNED NOT NULL DEFAULT 0,
            `result` MEDIUMTEXT NULL,
            `login` VARCHAR(100) NOT NULL,
            `ts_created` DATETIME NOT NULL,
            `ts_added` DATETIME NULL,
            `ts_undone` DATETIME NULL,
            `error` TEXT NULL,
            PRIMARY KEY (`idrun`),
            KEY `index_idsite` (`idsite`, `idrun`)");

        DbHelper::createTable(self::CONVERSION, "
            `idvisit` BIGINT UNSIGNED NOT NULL,
            `idgoal` INT NOT NULL,
            `buster` INT UNSIGNED NOT NULL,
            `idrun` INT UNSIGNED NOT NULL,
            `idlink_va` BIGINT UNSIGNED NOT NULL,
            `server_time` DATETIME NOT NULL,
            `flag_set` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`idvisit`, `idgoal`, `buster`),
            KEY `index_idrun` (`idrun`, `server_time`)");
    }

    public static function uninstall(): void
    {
        Db::dropTables([Common::prefixTable(self::RUN), Common::prefixTable(self::CONVERSION)]);
    }
}
