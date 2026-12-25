<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Fast;

use Piwik\Log\LoggerInterface;
use Piwik\Plugin\Manager;
use Piwik\Plugins\FeinwerkDataEngine\DataEngine;

/**
 * Tells the plugin Feinwerk Data Engine, where Matomo has it, which visits got conversions or lost them. Its fast copy of the
 * raw data notices new actions by itself, but not that something was added to old visits.
 */
class ChangedVisits
{
    /** @var callable */
    private $tell;
    /** @var callable */
    private $tellDays;

    /**
     * @param callable|null $tell function (int $idSite, int[] $idVisits): bool, as DataEngine::visitsChanged()
     * @param callable|null $tellDays function (int $idSite, string $firstDay, string $lastDay): void, as DataEngine::changed()
     */
    public function __construct(private readonly LoggerInterface $logger, ?callable $tell = null, ?callable $tellDays = null)
    {
        $this->tell = $tell ?? static function (int $idSite, array $idVisits): bool {
            if (!class_exists(DataEngine::class)) {
                return true; // nobody to tell
            }
            return method_exists(DataEngine::class, 'visitsChanged') && DataEngine::visitsChanged($idSite, $idVisits) !== false;
        };
        $this->tellDays = $tellDays ?? static function (int $idSite, string $firstDay, string $lastDay): void {
            // its files can be there without its tables
            if (Manager::getInstance()->isPluginActivated('FeinwerkDataEngine') && method_exists(DataEngine::class, 'changed')) {
                DataEngine::changed($idSite, $firstDay, $lastDay);
            }
        };
    }

    /**
     * Call it in the transaction of the change, as the last thing before the commit.
     *
     * @param int[] $idVisits
     * @return bool false if the copy does not know them now. Then a deadlock may have taken back the whole transaction
     *              without an exception: do not commit it
     */
    public function tell(int $idSite, array $idVisits): bool
    {
        if (!$idVisits) {
            return true;
        }
        try {
            return ($this->tell)($idSite, array_values(array_unique($idVisits)));
        } catch (\Throwable $e) {
            $this->logger->warning('Feinwerk Retroactive Goals: the fast copy could not be told about changed visits: {exception}', ['exception' => $e]);
            return false;
        }
    }

    /**
     * For a run that could not name each visit: any visit of these days can have changed. Call it outside of a transaction and
     * before Matomo is asked to process the reports of these days again, so that no report is made from the old copy.
     *
     * @param string $firstDay YYYY-MM-DD
     * @param string $lastDay YYYY-MM-DD
     */
    public function tellDays(int $idSite, string $firstDay, string $lastDay): void
    {
        try {
            ($this->tellDays)($idSite, $firstDay, $lastDay);
        } catch (\Throwable $e) {
            $this->logger->warning('Feinwerk Retroactive Goals: the fast copy could not be told about changed days: {exception}', ['exception' => $e]);
        }
    }
}
