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
use Piwik\Plugins\SitesManager\API as SitesManagerAPI;
use Piwik\Plugins\UsersManager\API;

/**
 * A site id, or the name of the screen shown first, such as `MultiSites`.
 */
class DefaultReport extends UserPreference
{
    public function getName(): string
    {
        return API::PREFERENCE_DEFAULT_REPORT;
    }

    public function getDefaultValue(string $userLogin)
    {
        $viewableSiteIds = SitesManagerAPI::getInstance()->getSitesIdWithAtLeastViewAccess($userLogin);
        if (!empty($viewableSiteIds)) {
            return reset($viewableSiteIds);
        }

        return false;
    }
}
