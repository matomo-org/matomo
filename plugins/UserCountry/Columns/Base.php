<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\UserCountry\Columns;

use Piwik\Common;
use Piwik\Exception\InvalidRequestParameterException;
use Matomo\Network\IPUtils;
use Piwik\Plugin\Dimension\VisitDimension;
use Piwik\Plugins\CoreHome\Columns\VisitIp;
use Piwik\Plugins\UserCountry\VisitorGeolocator;
use Piwik\Plugins\PrivacyManager\Config as PrivacyManagerConfig;
use Piwik\Tracker\Action;
use Piwik\Tracker\Visitor;
use Piwik\Tracker\Request;

abstract class Base extends VisitDimension
{
    /**
     * @var VisitorGeolocator
     */
    private $visitorGeolocator;

    protected function getUrlOverrideValueIfAllowed($urlParamToOverride, Request $request)
    {
        return self::getValueFromUrlParamsIfAllowed($urlParamToOverride, $request);
    }

    public static function getValueFromUrlParamsIfAllowed($urlParamToOverride, Request $request)
    {
        $value = Common::getRequestVar($urlParamToOverride, false, 'string', $request->getParams());

        if (!empty($value)) {
            if (!$request->isAuthenticated()) {
                Common::printDebug("WARN: Tracker API '$urlParamToOverride' was used with invalid token_auth");
                throw new InvalidRequestParameterException("Tracker API '$urlParamToOverride' was used, requires valid token_auth");
            }
            return $value;
        }

        return false;
    }

    /**
     * The location of an existing visit, detected again where this request brings consent into a
     * visit measured without it, and false otherwise.
     *
     * The location is detected when the visit starts. Where consent then arrives on the page the
     * visit arrived on, and lifts a policy's anonymisation of the IP, the visit's IP is written
     * again from this request (see {@see \Piwik\Plugins\CoreHome\Columns\VisitIp::onExistingVisit()}),
     * and the location follows it, as it would have had consent come first. A location set through
     * the tracking API on this request still takes precedence; one set on an earlier request of the
     * visit is replaced.
     *
     * A location column extending this class follows the new IP only by calling this method from
     * its own onExistingVisit(); one that does not keeps the value detected from the IP replaced.
     *
     * @param Action|null $action
     * @return mixed|false|null null clears a value nothing was detected for
     */
    protected function getLocationForExistingVisit(string $urlParamToOverride, Request $request, Visitor $visitor, $action)
    {
        $value = $this->getUrlOverrideValueIfAllowed($urlParamToOverride, $request);

        if (false !== $value || !VisitIp::isTakenAgainBy($request, $visitor, $action)) {
            return $value;
        }

        // nothing detected for this column clears it, rather than keeping the value detected from
        // the IP it replaces: the visit is located as one that started with consent would be
        $value = $this->onNewVisit($request, $visitor, $action);

        return false === $value ? null : $value;
    }

    public function getRequiredVisitFields()
    {
        return array('location_ip', 'location_browser_lang');
    }

    protected function getLocationDetail($userInfo, $locationKey)
    {
        $useLocationCache = empty($GLOBALS['PIWIK_TRACKER_LOCAL_TRACKING']);
        $location = $this->getVisitorGeolocator()->getLocation($userInfo, $useLocationCache);

        if (!isset($location[$locationKey])) {
            return false;
        }

        return $location[$locationKey];
    }

    protected function getVisitorGeolocator()
    {
        if ($this->visitorGeolocator === null) {
            $this->visitorGeolocator = new VisitorGeolocator();
        }

        return $this->visitorGeolocator;
    }

    protected function getUserInfo(Request $request, Visitor $visitor)
    {
        $ipAddress = $this->getIpAddress($visitor->getVisitorColumn('location_ip'), $request);
        $language  = $request->getBrowserLanguage();

        $userInfo  = array('lang' => $language, 'ip' => $ipAddress);

        return $userInfo;
    }

    private function getIpAddress($anonymizedIp, \Piwik\Tracker\Request $request)
    {
        $privacyConfig = new PrivacyManagerConfig();

        $ip = $request->getIp();

        if ($privacyConfig->useAnonymizedIpForVisitEnrichment) {
            $ip = $anonymizedIp;
        }

        $ipAddress = IPUtils::binaryToStringIP($ip);

        return $ipAddress;
    }
}
