<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\UsersManager\UserPreferences;

use Piwik\Http\BadRequestException;
use Piwik\Plugin\ThemeStyles;
use Piwik\Plugin\UserPreference;
use Piwik\Plugins\UsersManager\API;

class ThemeMode extends UserPreference
{
    public function getName(): string
    {
        return API::PREFERENCE_THEME_MODE;
    }

    /**
     * @return string
     */
    public function getDefaultValue(string $userLogin)
    {
        return API::PREFERENCE_DEFAULT_THEME_MODE;
    }

    public function validate($value, string $userLogin): void
    {
        if (!in_array($value, [ThemeStyles::AUTO_MODE, ThemeStyles::LIGHT_MODE, ThemeStyles::DARK_MODE], true)) {
            throw new BadRequestException('Invalid theme mode');
        }
    }
}
