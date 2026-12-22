<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals;

use Piwik\Http\HttpCodeException;

/**
 * Wrong input to an API method, answered with HTTP 400.
 */
class BadRequest extends \Exception implements HttpCodeException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 400);
    }
}
