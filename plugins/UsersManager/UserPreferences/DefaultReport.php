<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\UsersManager\UserPreferences;

use Piwik\Exception\UnexpectedWebsiteFoundException;
use Piwik\Http\BadRequestException;
use Piwik\Piwik;
use Piwik\Plugin\UserPreference;
use Piwik\Plugins\SitesManager\API as SitesManagerAPI;
use Piwik\Plugins\UsersManager\API;
use Piwik\Plugins\UsersManager\Model;
use Piwik\Site;

/**
 * A site id, or the name of the screen shown first, such as `MultiSites`.
 */
class DefaultReport extends UserPreference
{
    public function getName(): string
    {
        return API::PREFERENCE_DEFAULT_REPORT;
    }

    /**
     * @return int|false
     */
    public function getDefaultValue(string $userLogin)
    {
        $viewableSiteIds = SitesManagerAPI::getInstance()->getSitesIdWithAtLeastViewAccess($userLogin);
        if (!empty($viewableSiteIds)) {
            return reset($viewableSiteIds);
        }

        return false;
    }

    /**
     * Accepts `MultiSites`, the login plugin's name and the id of a site the user can view.
     */
    public function validate($value, string $userLogin): void
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (!is_string($value)) {
            throw new BadRequestException('Invalid default report');
        }

        if (in_array($value, ['MultiSites', Piwik::getLoginPluginName()], true)) {
            return;
        }

        if (ctype_digit($value) && $this->isSiteViewableByUser((int) $value, $userLogin)) {
            return;
        }

        throw new BadRequestException('Invalid default report');
    }

    private function isSiteViewableByUser(int $idSite, string $userLogin): bool
    {
        if ($userLogin === Piwik::getCurrentUserLogin()) {
            return Piwik::isUserHasViewAccess($idSite) && $this->siteExists($idSite);
        }

        if (Piwik::hasTheUserSuperUserAccess($userLogin)) {
            return $this->siteExists($idSite);
        }

        // a super user may store the preference for another login, whose access has to be looked up directly
        $idSites = array_column((new Model())->getSitesAccessFromUser($userLogin), 'site');

        return in_array($idSite, array_map('intval', $idSites), true);
    }

    private function siteExists(int $idSite): bool
    {
        try {
            // view access short-circuits for super users, so confirm the site still exists
            new Site($idSite);
        } catch (UnexpectedWebsiteFoundException $e) {
            return false;
        }

        return true;
    }
}
