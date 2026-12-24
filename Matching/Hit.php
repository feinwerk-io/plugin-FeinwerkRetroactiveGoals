<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Matching;

/**
 * An action of an earlier visit that converts the goal and has no conversion yet.
 */
class Hit
{
    /** @var int */
    public $idLinkVa;
    /** @var string UTC, as in log_link_visit_action */
    public $serverTime;
    /** @var int|null null for a site search, for which Matomo stores no URL */
    public $idActionUrl;
    /** @var int */
    public $buster;
    /** @var float */
    public $revenue;
    /** @var int page views of the visit up to this action */
    public $pageviewsBefore;
}
