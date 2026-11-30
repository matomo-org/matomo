<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\UsersManager\UserPreferences;

use Piwik\Config\GeneralConfig;
use Piwik\Plugin\UserPreference;
use Piwik\Plugins\UsersManager\API;

class DefaultReportDate extends UserPreference
{
    public function getName(): string
    {
        return API::PREFERENCE_DEFAULT_REPORT_DATE;
    }

    public function getDefaultValue(string $userLogin)
    {
        return GeneralConfig::getStringConfigValue('default_day', '');
    }
}
