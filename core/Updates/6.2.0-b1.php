<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Updates;

use Piwik\Access;
use Piwik\Plugins\SitesManager\Model as SitesManagerModel;
use Piwik\Policy\PolicyManager;
use Piwik\Updater;
use Piwik\Updates;

/**
 * Keeps a setting turned off for all websites turned off on the websites that turned a compliance
 * policy on for themselves. Before this version, an instance wide "not enforced" state also answered
 * for those websites; it now leaves them to their own policy.
 */
class Updates_6_2_0_b1 extends Updates
{
    /**
     * @return void
     */
    public function doUpdate(Updater $updater)
    {
        Access::doAsSuperUser(function () {
            $settings = [];
            foreach (PolicyManager::getAllPolicies() as $policy) {
                foreach (PolicyManager::getAllControlledSettings($policy) as $setting) {
                    $settings[$setting] = $setting;
                }
            }

            $idSites = null;

            foreach ($settings as $setting) {
                // the state of these is not stored, or is pinned in config.ini.php, so it reads as before
                if (!$setting::isEnforcementWritable(null) || false !== $setting::getStoredEnforcementState(null)) {
                    continue;
                }

                $idSites = $idSites ?? (new SitesManagerModel())->getSitesId();

                foreach ($idSites as $idSite) {
                    $idSite = (int) $idSite;

                    // without a state of its own, the website used to follow the instance wide
                    // "not enforced", which is what it is given explicitly now
                    if (null === $setting::getStoredEnforcementState($idSite) && $setting::isEnforced($idSite)) {
                        $setting::setEnforced(false, $idSite);
                    }
                }
            }
        });
    }
}
