<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\DevicesDetection\Columns;

use Piwik\Container\StaticContainer;
use Piwik\DeviceDetector\DeviceDetectorFactory;
use Piwik\Plugin\Dimension\VisitDimension;
use Piwik\Plugins\CoreHome\Columns\Consent;
use Piwik\Tracker\Action;
use Piwik\Tracker\Request;
use Piwik\Tracker\Visitor;

abstract class Base extends VisitDimension
{
    protected function getUAParser($userAgent, $clientHints)
    {
        return StaticContainer::get(DeviceDetectorFactory::class)->makeInstance($userAgent, $clientHints);
    }

    /**
     * Whether what was withheld from this visit is detected from this request: the one that
     * brings the visitor's consent into the visit, reporting the device the visit was measured on.
     *
     * A request matched to the visit can describe another device than the one it was measured
     * from. Its details would then be mixed with the device and browser kept from the first
     * request, so the visit is left as it was. The device type, brand, browser, operating system
     * and major browser version are compared, as the visit holds them: the same browser on the
     * same page cannot change its major version. The major operating system version is not, as
     * client hints sent only with the consent can change it. The same device is also left as it
     * was when only the consent request sends client hints, since the brand or browser they
     * reveal do not match.
     *
     * Conversions already recorded keep the device details stored when they were recorded.
     *
     * Each of the device columns asks this once per request, so the answer is kept in the
     * request metadata.
     *
     * @param Action|null $action
     */
    protected function isWithheldDetectedFrom(Request $request, Visitor $visitor, $action): bool
    {
        $isWithheldDetected = $request->getMetadata('DevicesDetection', 'isWithheldDetectedFrom');

        if (null === $isWithheldDetected) {
            $isWithheldDetected = $this->detectsWithheldFrom($request, $visitor, $action);
            $request->setMetadata('DevicesDetection', 'isWithheldDetectedFrom', $isWithheldDetected);
        }

        return $isWithheldDetected;
    }

    /**
     * @param Action|null $action
     */
    private function detectsWithheldFrom(Request $request, Visitor $visitor, $action): bool
    {
        if (!Consent::isBroughtIntoVisitBy($request, $visitor, $action)) {
            return false;
        }

        $detected = [
            'config_device_type' => (new DeviceType())->onNewVisit($request, $visitor, $action),
            'config_device_brand' => (new DeviceBrand())->onNewVisit($request, $visitor, $action),
            'config_browser_name' => (new BrowserName())->onNewVisit($request, $visitor, $action),
            'config_os' => (new Os())->onNewVisit($request, $visitor, $action),
        ];

        foreach ($detected as $column => $value) {
            if ((string) $value !== (string) $visitor->getImmutableVisitorColumn($column)) {
                return false;
            }
        }

        return $this->majorVersion((string) (new BrowserVersion())->onNewVisit($request, $visitor, $action))
            === $this->majorVersion((string) $visitor->getImmutableVisitorColumn('config_browser_version'));
    }

    private function majorVersion(string $version): string
    {
        return explode('.', $version, 2)[0];
    }
}
