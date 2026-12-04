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

    /**
     * Whether a site in the segment filter's list keeps the segment for consented visitors. Only a
     * site the user can view does, since the list also takes site parameters no access check
     * covers. A request for all websites arrives as site 0: it keeps the segment only where every
     * site the user can view does.
     *
     * @param list<int> $viewableIdSites the sites the current user can view
     */
    private static function isScreenResolutionStoredForConsentedVisitsOf(int $idSite, array $viewableIdSites): bool
    {
        if ($idSite > 0) {
            return in_array($idSite, $viewableIdSites, true)
                && self::isScreenResolutionStoredForConsentedVisits($idSite);
        }

        foreach ($viewableIdSites as $viewableIdSite) {
            if (!self::isScreenResolutionStoredForConsentedVisits($viewableIdSite)) {
                return false;
            }
        }

        return !empty($viewableIdSites);
    }

    public function filterSegments(SegmentsList &$list, array $idSites)
    {
        $limitSegmentsSettingEnabled = false;
        if (empty($idSites)) {
            $limitSegmentsSettingEnabled = LimitSegments::getInstance()->getValue();
        } else {
            // looked up once, as the list can name many sites
            $viewableIdSites = null;
            foreach ($idSites as $idsite) {
                if (!LimitSegments::getInstance($idsite)->getValue()) {
                    continue;
                }

                $viewableIdSites ??= self::getViewableSites('all');

                // a site storing the screen resolution for consented visitors keeps this segment
                // even where segments are limited: only consented visits hold a value for it there
                $limitSegmentsSettingEnabled |= !self::isScreenResolutionStoredForConsentedVisitsOf((int) $idsite, $viewableIdSites);
            }
        }
        if ($limitSegmentsSettingEnabled) {
            $list->remove('General_Visitors', 'resolution');
        }
    }
}
