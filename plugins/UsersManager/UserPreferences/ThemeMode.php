<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\UsersManager\UserPreferences;

use Piwik\Plugin\UserPreference;
use Piwik\Plugins\UsersManager\API;

class ThemeMode extends UserPreference
{
    public function getName(): string
    {
        return API::PREFERENCE_THEME_MODE;
    }

    public function getDefaultValue(string $userLogin)
    {
        return API::PREFERENCE_DEFAULT_THEME_MODE;
    }
}
