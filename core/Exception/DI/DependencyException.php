<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Exception\DI;

/**
 * Thrown when a container entry, or the class or interface of that name, cannot be resolved, e.g. because of a
 * circular dependency or because no entry defines which class implements an interface.
 *
 * @api
 */
class DependencyException extends \DI\DependencyException
{
}
