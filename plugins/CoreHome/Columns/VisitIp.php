<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CoreHome\Columns;

use Piwik\Columns\DimensionSegmentFactory;
use Piwik\Common;
use Piwik\Metrics\Formatter;
use Matomo\Network\IPUtils;
use Piwik\Piwik;
use Piwik\Plugin\Dimension\VisitDimension;
use Piwik\Plugin\Segment;
use Piwik\Plugins\PrivacyManager\Config as PrivacyManagerConfig;
use Piwik\Segment\SegmentsList;
use Piwik\Tracker\Action;
use Piwik\Tracker\Request;
use Piwik\Tracker\Visitor;

/**
 * Dimension for the log_visit.location_ip column. This column is added in the CREATE TABLE
 * statement, so this dimension exists only to configure a segment.
 */
class VisitIp extends VisitDimension
{
    protected $columnName = 'location_ip';
    protected $type = self::TYPE_BINARY;
    protected $allowAnonymous = false;
    protected $segmentName = 'visitIp';
    protected $nameSingular = 'General_VisitorIP';
    protected $namePlural = 'General_VisitorIPs';
    protected $sqlFilterValue = array('Matomo\Network\IPUtils', 'stringToBinaryIP');

    /**
     * Request metadata set where the visit's IP is taken again from the request, see isTakenAgainBy().
     */
    public const TAKEN_AGAIN_METADATA = 'isVisitIpTakenAgain';

    /**
     * The IP is set once, when the visit starts. The exception is the request that brings consent
     * into a visit measured without it: the IP stored for that visit was anonymised as the visit's
     * lack of consent required, and the visit is the consented one from here on.
     *
     * A consented visit starts from the IP of the request that starts it, rather than the one stored
     * on the visit it was recognised as, whose anonymisation did not have the consent to lift. Both
     * apply only where a policy anonymises the IP more than the site's own settings do, see
     * {@see isAnonymisationLiftedByConsent()}, and only to a request from the address the visit's
     * IP was stored from: elsewhere the IP is taken exactly as it would be without consent.
     *
     * The value written is the one {@see \Piwik\Plugins\CoreHome\Tracker\VisitRequestProcessor}
     * already prepared for this request, anonymised as the consent allows.
     *
     * @param Action|null $action
     * @return string|false
     */
    public function onExistingVisit(Request $request, Visitor $visitor, $action)
    {
        if (!self::isTakenAgainBy($request)) {
            return false;
        }

        return $visitor->getVisitorColumn($this->columnName);
    }

    /**
     * Whether the visit's IP was taken again from this request: it brings consent into a visit
     * measured without it, consent lifts the IP anonymisation a policy enforces on the site, and
     * it comes from the address the visit's IP was stored from. Consent lifting only other
     * settings, or a request from another address, leaves the IP, and the location detected from
     * it, as they were.
     *
     * Decided by {@see \Piwik\Plugins\CoreHome\Tracker\VisitRequestProcessor} before the visit's
     * dimensions are measured, so any of them can ask.
     */
    public static function isTakenAgainBy(Request $request): bool
    {
        return true === $request->getMetadata('CoreHome', self::TAKEN_AGAIN_METADATA);
    }

    /**
     * Whether a compliance policy anonymises the IP on this site more than the site's own
     * settings do, so that consent has something to lift about it. Reads the tracker cache.
     */
    public static function isAnonymisationLiftedByConsent(int $idSite): bool
    {
        if ($idSite <= 0) {
            return false;
        }

        return (new PrivacyManagerConfig($idSite))->isConfiguredValueOverriddenByPolicy(
            ['ipAnonymizerEnabled', 'ipAddressMaskLength']
        );
    }

    public function getAcceptValues()
    {
        return Piwik::translate('General_VisitorIPSegmentHelp', ['13.54.122.1', '<code>visitIp>13.54.122.0;visitIp<13.54.122.255</code>']);
    }

    public function formatValue($value, $idSite, Formatter $formatter)
    {
        $value = Common::hex2bin($value);
        $value = IPUtils::binaryToStringIP($value);
        return $value;
    }

    public function configureSegments(SegmentsList $segmentsList, DimensionSegmentFactory $dimensionSegmentFactory)
    {
        $segment = new Segment();
        $segment->setType(Segment::TYPE_METRIC); // we cannot remove this for now as it would assign dimension based on text type
        $segmentsList->addSegment($dimensionSegmentFactory->createSegment($segment));
    }
}
