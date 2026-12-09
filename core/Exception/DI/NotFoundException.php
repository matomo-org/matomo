<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Exception\DI;

/**
 * Thrown when a name requested from the container is neither a container entry nor the name of an existing class or
 * interface.
 *
 * @api
 */
class NotFoundException extends \DI\NotFoundException
{
}
