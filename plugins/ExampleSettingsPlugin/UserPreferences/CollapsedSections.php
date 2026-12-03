<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\ExampleSettingsPlugin\UserPreferences;

use Piwik\Plugin\UserPreference;
use Piwik\Settings\FieldConfig;

/**
 * Defines a user preference that is not shown on the personal settings page. It is stored and read with
 * `UsersManager.setUserPreference` and `UsersManager.getUserPreference`, e.g. from JavaScript.
 *
 * Usage like this:
 * \Piwik\Plugins\UsersManager\API::getInstance()->getUserPreference('exampleCollapsedSections');
 */
class CollapsedSections extends UserPreference
{
    public function getName(): string
    {
        return 'exampleCollapsedSections';
    }

    public function getType(): ?string
    {
        return FieldConfig::TYPE_ARRAY;
    }

    /**
     * @return list<string>
     */
    public function getDefaultValue(string $userLogin)
    {
        return [];
    }
}
