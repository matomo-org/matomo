<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Resolution;

use Piwik\Access;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Plugins\Resolution\Settings\ScreenResolutionDetectionDisabled;
use Piwik\Plugins\SegmentEditor\Settings\LimitSegments;
use Piwik\Segment\SegmentsList;
use Piwik\Site;
use Piwik\Tracker\Cache as TrackerCache;

class Resolution extends \Piwik\Plugin
{
    public function registerEvents()
    {
        return [
            'Segment.filterSegments' => 'filterSegments',
        ];
    }

    /**
     * Check if compliance policy disables screen resolution detection
     *
     * @param bool $hasConsent Whether the visit being measured holds the visitor's consent. The
     *                         policy's restriction does not apply to a consented visit; callers
     *                         that are not measuring a visit leave it at false.
     * @throws \Piwik\Exception\DI\DependencyException
     * @throws \Piwik\Exception\DI\NotFoundException
     */
    public static function isScreenResolutionDetectionDisabledByCompliancePolicy(?int $idSite = null, bool $hasConsent = false): bool
    {
        if ($hasConsent) {
            return false;
        }

        $cache = TrackerCache::getCacheWebsiteAttributes($idSite);
        $cacheKey = ScreenResolutionDetectionDisabled::class;
        return (($cache[$cacheKey] ?? false) === true);
    }

    /**
     * Whether the screen resolution report and segment are withheld for the site.
     *
     * @internal
     */
    public static function isScreenResolutionReportHiddenForSite(int $idSite): bool
    {
        return self::isScreenResolutionDetectionDisabledByCompliancePolicy($idSite)
            && !self::isScreenResolutionStoredForConsentedVisits($idSite);
    }

    /**
     * Whether the site stores the screen resolution for consented visitors while the policy
     * disables its detection for everyone else, so that the report and segment have something
     * to show. Consent is measured where tracking measures it, so the two stay in step.
     *
     * @internal
     */
    public static function isScreenResolutionStoredForConsentedVisits(int $idSite): bool
    {
        return self::isScreenResolutionDetectionDisabledByCompliancePolicy($idSite)
            && ConsentAwareAnalytics::isMeasuredForSite($idSite);
    }

    /**
     * The sites of the given list that exist and that the current user can view.
     *
     * @param mixed $idSites as accepted by Site::getIdSitesFromIdSitesString()
     * @return list<int>
     * @internal
     */
    public static function getViewableSites($idSites): array
    {
        $viewable = array_map('intval', Access::getInstance()->getSitesIdWithAtLeastViewAccess());

        return array_values(array_intersect(Site::getIdSitesFromIdSitesString($idSites), $viewable));
    }

    public function filterSegments(SegmentsList &$list, array $idSites)
    {
        $limitSegmentsSettingEnabled = false;
        if (empty($idSites)) {
            $limitSegmentsSettingEnabled = LimitSegments::getInstance()->getValue();
        } else {
            foreach ($idSites as $idsite) {
                $limitSegmentsSettingEnabled |= LimitSegments::getInstance($idsite)->getValue();
            }

            // A single site storing the screen resolution for consented visitors keeps the segment
            // although the policy limits segments there, since it has consented visits to segment
            // by. Several sites, or all of them (site 0), are left as the setting has them, as for
            // the device model segment, so that listing segments does not read every site's
            // tracker cache. Only a site the user can view keeps it: the list also takes site
            // parameters no access check covers.
            $idSites = array_values(array_unique(array_map('intval', $idSites)));
            if (
                $limitSegmentsSettingEnabled
                && 1 === count($idSites)
                && $idSites[0] > 0
                && [] !== self::getViewableSites($idSites[0])
                && self::isScreenResolutionStoredForConsentedVisits($idSites[0])
            ) {
                $limitSegmentsSettingEnabled = false;
            }
        }
        if ($limitSegmentsSettingEnabled) {
            $list->remove('General_Visitors', 'resolution');
        }
    }
}
