<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\DevicesDetection\tests\Integration;

use Piwik\API\Request;
use Piwik\Common;
use Piwik\Config;
use Piwik\DataTable;
use Piwik\Date;
use Piwik\Db;
use Piwik\Plugins\DevicesDetection\Reports\GetModel;
use Piwik\Plugins\DevicesDetection\Settings\DeviceModelDetectionDisabled;
use Piwik\Plugins\DevicesDetection\Settings\OnlyMajorVersions;
use Piwik\Plugins\PrivacyManager\Config as PrivacyManagerConfig;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics as ConsentAwareAnalyticsSetting;
use Piwik\Policy\CnilPolicy;
use Piwik\Policy\PolicyManager;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Cache;

/**
 * A compliance policy can withhold the device model and all but the major browser and operating
 * system versions from every visitor. On a site measuring consent-aware analytics, a visitor who
 * has consented is measured as if the policy did not restrict them.
 *
 * @group DevicesDetection
 * @group Plugins
 */
class DeviceConsentTest extends IntegrationTestCase
{
    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4_1 like Mac OS X) AppleWebKit/605.1.15 '
        . '(KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1';

    private const FULL = ['iPhone', '17.4', '17.4'];
    private const RESTRICTED = ['generic smartphone', '17', '17'];

    /** @var int */
    private $idSite;

    /** @var int */
    private $idSiteOther;

    /** @var Date */
    private $testDate;

    /** @var \MatomoTracker */
    private $tracker;

    public function setUp(): void
    {
        parent::setUp();

        $this->idSite = Fixture::createWebsite('2024-01-01 00:00:00', 0, 'Device consent', 'http://example.com');
        $this->idSiteOther = Fixture::createWebsite('2024-01-01 00:00:00', 0, 'Other', 'http://example.org');
        $this->testDate = Date::factory('2024-01-02 10:00:00');

        $this->tracker = $this->makeTracker($this->idSite);

        $this->setConsentAwareAnalytics($this->idSite, true);

        FakeAccess::$superUser = true;
    }

    public function tearDown(): void
    {
        FakeAccess::$superUser = true;
        FakeAccess::$idSitesView = [];
        unset($_GET['idsite']);
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, false);
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, false, $this->idSite);
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, false, $this->idSiteOther);
        $this->setForcedCookielessTracking(false);
        DeviceModelDetectionDisabled::setEnforced(null, $this->idSite);
        OnlyMajorVersions::setEnforced(null, $this->idSite);
        ConsentAwareAnalyticsSetting::setEnabled(false);
        unset($_GET['idSite']);
        Cache::deleteTrackerCache();

        parent::tearDown();
    }

    /**
     * Only the exact flag consent=1 is consent. Anything else is treated as no consent.
     *
     * @dataProvider getConsentValues
     */
    public function testANewVisitIsRestrictedUnlessTheRequestCarriesConsent(?string $consent, array $expected): void
    {
        $this->enforcePolicy();

        $this->trackPageView($consent);

        $this->assertSame(1, $this->countVisits());
        $this->assertSame($expected, $this->fetchDeviceColumns());
    }

    public function getConsentValues(): iterable
    {
        yield 'consent=1' => ['1', self::FULL];
        yield 'no flag' => [null, self::RESTRICTED];
        yield 'consent=0' => ['0', self::RESTRICTED];
        yield 'empty consent' => ['', self::RESTRICTED];
        yield 'consent=true' => ['true', self::RESTRICTED];
        yield 'consent=2' => ['2', self::RESTRICTED];
        yield 'consent= 1' => [' 1', self::RESTRICTED];
        yield 'consent=1.0' => ['1.0', self::RESTRICTED];
    }

    public function testAConsentFlagSentAsAnArrayIsNotConsent(): void
    {
        $this->enforcePolicy();

        $this->prepareRequest(null, 'landing');
        $this->tracker->setCustomTrackingParameter('consent[]', '1');
        Fixture::checkResponse($this->tracker->doTrackPageView('Landing'));

        $this->assertSame(self::RESTRICTED, $this->fetchDeviceColumns());
    }

    /**
     * Every combination of what withholds device details from the site, whether the site measures
     * consent, and how consent reaches the visit.
     *
     * A column is withheld from a visit while something withholds it from the site and the visit
     * holds no consent the site measures. Consent is measured where consent-aware analytics is on
     * for the site or the instance and cookieless tracking is not forced. Consent on the arrival
     * page fills in the visit; consent after navigating starts a visit of its own wherever
     * something is withheld for consent to lift.
     *
     * @dataProvider getTrackingStates
     */
    public function testEachStateStoresWhatItsRestrictionsAndConsentAllow(string $restriction, string $measurement, string $scenario): void
    {
        $this->applyRestriction($restriction);
        $this->applyMeasurement($measurement);

        $restrictsModel = in_array($restriction, ['policy', 'model', 'both'], true);
        $restrictsVersions = in_array($restriction, ['policy', 'versions', 'both'], true);
        $measured = in_array($measurement, ['site', 'instance'], true);

        $withheld = $this->columns($restrictsModel, $restrictsVersions);
        $consented = $this->columns($restrictsModel && !$measured, $restrictsVersions && !$measured);
        $recorded = $measured ? '1' : '';

        switch ($scenario) {
            case 'new visit with consent':
                $this->trackPageView('1', 'landing');
                $expected = [[$consented, $recorded]];
                break;
            case 'new visit without consent':
                $this->trackPageView(null, 'landing');
                $expected = [[$withheld, '']];
                break;
            case 'consent on the arrival page':
                $this->trackPageView(null, 'landing');
                $this->trackPageView('1', 'landing');
                $expected = [[$consented, $recorded]];
                break;
            default:
                $this->trackPageView(null, 'landing');
                $this->trackPageView(null, 'other');
                $this->trackPageView('1', 'other');
                $expected = $measured && 'none' !== $restriction
                    ? [[$withheld, ''], [$consented, '1']]
                    : [[$withheld, $recorded]];
        }

        $this->assertVisits($expected);
    }

    public function getTrackingStates(): iterable
    {
        $restrictions = ['none', 'policy', 'model', 'versions', 'both'];
        $measurements = ['off', 'site', 'instance', 'site, cookieless forced'];
        $scenarios = [
            'new visit with consent',
            'new visit without consent',
            'consent on the arrival page',
            'consent after navigating',
        ];

        foreach ($restrictions as $restriction) {
            foreach ($measurements as $measurement) {
                foreach ($scenarios as $scenario) {
                    yield "$restriction / $measurement / $scenario" => [$restriction, $measurement, $scenario];
                }
            }
        }
    }

    /**
     * Anything that names the arrival page brings consent to the visit there. Once the visitor has
     * moved on, only an interaction - a page view or a site search - can start a consented visit;
     * anything else leaves the visit as it was, because it cannot start one and the visit it lands
     * on was measured without consent.
     *
     * @dataProvider getConsentingActions
     */
    public function testConsentSentWithAnotherActionCountsOnlyOnTheArrivalPage(string $kind, bool $movedOn): void
    {
        $this->enforcePolicy();

        $this->trackPageView(null, 'landing');
        if ($movedOn) {
            $this->trackPageView(null, 'other');
        }

        $this->trackAction($kind, '1', $movedOn ? 'other' : 'landing');

        if (!$movedOn) {
            $this->assertVisits([[self::FULL, '1']]);
        } elseif ('site search' === $kind) {
            $this->assertVisits([[self::RESTRICTED, ''], [self::FULL, '1']]);
        } else {
            $this->assertVisits([[self::RESTRICTED, '']]);
        }
    }

    public function getConsentingActions(): iterable
    {
        foreach (['ping', 'event', 'download', 'outlink', 'site search', 'content impression', 'goal'] as $kind) {
            yield "$kind on the arrival page" => [$kind, false];
            yield "$kind after moving on" => [$kind, true];
        }
    }

    /**
     * @dataProvider getBulkScenarios
     */
    public function testConsentInABulkRequestCountsAsItWouldSentAlone(bool $movedOn, array $expected): void
    {
        $this->enforcePolicy();
        $this->tracker->enableBulkTracking();

        $this->queuePageView(null, 'landing');
        if ($movedOn) {
            $this->queuePageView(null, 'other');
        }
        $this->queuePageView('1', $movedOn ? 'other' : 'landing');

        Fixture::checkBulkTrackingResponse($this->tracker->doBulkTrack());

        $this->assertVisits($expected);
    }

    public function getBulkScenarios(): iterable
    {
        yield 'consent on the arrival page' => [false, [[self::FULL, '1']]];
        yield 'consent after navigating' => [true, [[self::RESTRICTED, ''], [self::FULL, '1']]];
    }

    /**
     * A request matched to the visit can describe another device than the one the visit was
     * measured from. Its details are not mixed into the visit: consent is recorded, and what was
     * withheld stays withheld. The same device on the arrival page is filled in (see the matrix).
     */
    public function testConsentFromAnotherDeviceDoesNotFillInTheVisit(): void
    {
        $this->enforcePolicy();

        $this->trackPageView(null, 'landing');
        $browser = $this->fetchVisitColumn('config_browser_name');

        $this->setClientHintsForDifferentDevice();
        $this->trackPageView('1', 'landing');

        $this->assertVisits([[self::RESTRICTED, '1']]);
        $this->assertSame($browser, $this->fetchVisitColumn('config_browser_name'));
    }

    /**
     * Each part of the device the visit was measured on is compared on its own: a consent request
     * differing in any one of them leaves the visit as it was, and one from the same device fills
     * it in.
     *
     * @dataProvider getDevicesDifferingInOnePart
     */
    public function testConsentFillsInTheVisitOnlyFromTheSameDevice(string $first, string $second, bool $filledIn): void
    {
        $this->enforcePolicy();

        $this->tracker->setUserAgent($first);
        $this->trackPageView(null, 'landing');
        $measured = $this->fetchDeviceColumns();
        $os = $this->fetchVisitColumn('config_os');

        $this->tracker->setUserAgent($second);
        $this->trackPageView('1', 'landing');

        $this->assertSame(1, $this->countVisits());
        $this->assertSame('1', (string) $this->fetchVisitColumn('consent'));
        $this->assertSame($os, $this->fetchVisitColumn('config_os'));

        if ($filledIn) {
            $this->assertNotSame($measured, $this->fetchDeviceColumns());
        } else {
            $this->assertSame($measured, $this->fetchDeviceColumns());
        }
    }

    /**
     * A conversion keeps the device details stored when it was recorded: consent later on the
     * arrival page fills in the visit, not the conversions it already has. A conversion recorded
     * after the consent reports the model.
     */
    public function testConsentDoesNotFillInConversionsAlreadyRecorded(): void
    {
        $this->enforcePolicy();

        $this->trackPageView(null, 'landing');
        $this->trackAction('goal', null, 'landing');
        $this->trackPageView('1', 'landing');
        $this->trackAction('goal', null, 'landing');

        $this->assertVisits([[self::FULL, '1']]);
        $this->assertSame(['generic smartphone', 'iPhone'], $this->fetchConversionModels());
    }

    /**
     * A user agent can report an older operating system than the client hints the visit was
     * measured with: Windows 11 reports itself as Windows 10. A consent request without client
     * hints does not write that older major version over the one they revealed, while one with
     * them fills in the full version.
     *
     * @dataProvider getConsentRequestClientHints
     */
    public function testConsentWithoutClientHintsKeepsTheOperatingSystemTheyRevealed(bool $withClientHints, string $expectedOsVersion): void
    {
        $this->enforcePolicy();
        $windows = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.6099.71 Safari/537.36';

        $this->tracker->setUserAgent($windows);
        $this->setWindows11ClientHints();
        $this->trackPageView(null, 'landing');
        $this->assertSame('11', (string) $this->fetchVisitColumn('config_os_version'));

        if (!$withClientHints) {
            $this->tracker->setClientHints();
        }
        $this->trackPageView('1', 'landing');

        $this->assertSame(1, $this->countVisits());
        $this->assertSame('1', (string) $this->fetchVisitColumn('consent'));
        $this->assertSame($expectedOsVersion, (string) $this->fetchVisitColumn('config_os_version'));
    }

    public function getConsentRequestClientHints(): iterable
    {
        yield 'without client hints' => [false, '11'];
        yield 'with client hints' => [true, '11'];
    }

    public function getDevicesDifferingInOnePart(): iterable
    {
        $windows = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.6099.71 Safari/537.36';
        $linux = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.6099.71 Safari/537.36';
        $windowsFirefox = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:120.0) Gecko/20100101 Firefox/120.0.1';
        $samsungPhone = 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.6099.43 Mobile Safari/537.36';
        $pixelPhone = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.6099.43 Mobile Safari/537.36';
        $windowsChrome119 = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/119.0.6045.160 Safari/537.36';
        $windowsLaterMinor = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.6099.130 Safari/537.36';
        $otherSamsungPhone = 'Mozilla/5.0 (Linux; Android 13; SM-A536B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/119.0.6045.163 Mobile Safari/537.36';
        $otherIphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 '
            . '(KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';
        $samsungInternetPhone = 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) '
            . 'SamsungBrowser/23.0 Chrome/115.0.0.0 Mobile Safari/537.36';
        $samsungInternetTablet = 'Mozilla/5.0 (Linux; Android 14; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) '
            . 'SamsungBrowser/23.0 Chrome/115.0.0.0 Safari/537.36';

        yield 'another operating system' => [$windows, $linux, false];
        yield 'another browser' => [$windows, $windowsFirefox, false];
        yield 'another brand' => [$samsungPhone, $pixelPhone, false];
        yield 'another device type' => [$samsungInternetPhone, $samsungInternetTablet, false];
        yield 'another major browser version' => [$windows, $windowsChrome119, false];
        yield 'another phone of the same brand' => [$samsungPhone, $otherSamsungPhone, false];
        yield 'another iPhone' => [self::IPHONE, $otherIphone, false];
        yield 'the same browser on a later minor version' => [$windows, $windowsLaterMinor, true];
        yield 'the same desktop' => [$windows, $windows, true];
        yield 'the same phone' => [$samsungPhone, $samsungPhone, true];
    }

    /**
     * What a visit stored before the policy was enforced is not restricted afterwards. Enforcing the
     * policy changes how the visitor is recognised, so later requests may start a visit of their
     * own; that one is measured under the policy, and consent on its arrival page fills it in.
     */
    public function testAPolicyEnforcedPartWayThroughAVisitDoesNotRestrictWhatItHolds(): void
    {
        $this->trackPageView(null, 'landing');
        $this->enforcePolicy();

        $this->trackPageView(null, 'landing');
        $this->assertSame(self::FULL, $this->fetchDeviceColumns(0));

        $this->trackPageView('1', 'landing');
        $this->assertSame(self::FULL, $this->fetchDeviceColumns(0));

        $latest = $this->countVisits() - 1;
        $this->assertSame(self::FULL, $this->fetchDeviceColumns($latest));
        $this->assertSame('1', (string) $this->fetchVisitColumn('consent', $latest));
    }

    /**
     * Consent is not measured once cookieless tracking is forced, so it fills in nothing from then
     * on, on any visit.
     */
    public function testForcingCookielessTrackingPartWayThroughAVisitStopsConsentFillingItIn(): void
    {
        $this->enforcePolicy();

        $this->trackPageView(null, 'landing');
        $this->setForcedCookielessTracking(true);
        $this->trackPageView('1', 'landing');

        for ($offset = 0; $offset < $this->countVisits(); $offset++) {
            $this->assertSame(self::RESTRICTED, $this->fetchDeviceColumns($offset));
            $this->assertSame('', (string) $this->fetchVisitColumn('consent', $offset));
        }
    }

    public function testForcingCookielessTrackingPartWayThroughAConsentedVisitKeepsWhatItHolds(): void
    {
        $this->enforcePolicy();

        $this->trackPageView('1', 'landing');
        $this->setForcedCookielessTracking(true);
        $this->trackPageView(null, 'landing');

        $this->assertSame(self::FULL, $this->fetchDeviceColumns(0));
    }

    /**
     * Once the policy is lifted nothing is withheld for consent to lift, so the consent is recorded
     * but the visit is not detected again: it keeps what it was measured with.
     */
    public function testLiftingThePolicyPartWayThroughAVisitRecordsConsentWithoutDetectingAgain(): void
    {
        $this->enforcePolicy();

        $this->trackPageView(null, 'landing');
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, false, $this->idSite);
        Cache::deleteTrackerCache();
        $this->trackPageView('1', 'landing');

        $this->assertVisits([[self::RESTRICTED, '1']]);
    }

    public function getConsentFlags(): iterable
    {
        yield 'consent=1' => ['1'];
        yield 'no flag' => [null];
        yield 'consent=0' => ['0'];
    }

    public function testALaterRequestWithoutTheFlagDoesNotRestrictAConsentedVisit(): void
    {
        $this->enforcePolicy();

        $this->trackPageView('1', 'landing');
        $this->trackPageView(null, 'other');

        $this->assertSame(1, $this->countVisits());
        $this->assertSame(self::FULL, $this->fetchDeviceColumns());
    }

    /**
     * What was detected when consent reached the visit stays. A later request, consented or not,
     * does not detect it again.
     *
     * @dataProvider getConsentFlags
     */
    public function testALaterRequestDoesNotDetectAConsentedVisitAgain(?string $consent): void
    {
        $this->enforcePolicy();

        $this->trackPageView('1', 'landing');
        $this->setClientHintsForDifferentDevice();
        $this->trackPageView($consent, 'other');

        $this->assertSame(1, $this->countVisits());
        $this->assertSame(self::FULL, $this->fetchDeviceColumns());
    }

    /**
     * Baseline: where nothing is withheld there is nothing for consent to replace, so a later
     * consented request leaves the visit as it is today.
     */
    public function testALaterConsentedRequestDoesNotDetectAVisitAgainWhenNoPolicyIsEnforced(): void
    {
        $this->trackPageView(null, 'landing');
        $this->setClientHintsForDifferentDevice();
        $this->trackPageView('1', 'landing');

        $this->assertSame(1, $this->countVisits());
        $this->assertSame(self::FULL, $this->fetchDeviceColumns());
    }

    /**
     * Turning consent-aware analytics off does not take back what a consented visit holds, and
     * from then on visits are restricted whatever the request reports.
     */
    public function testTurningConsentAwareAnalyticsOffRestrictsOnlyWhatIsMeasuredAfterwards(): void
    {
        $this->enforcePolicy();

        $this->trackPageView('1', 'landing');
        $this->setConsentAwareAnalytics($this->idSite, false);
        $this->trackPageView('1', 'other');

        $this->assertSame(1, $this->countVisits());
        $this->assertSame(self::FULL, $this->fetchDeviceColumns());

        $this->forceNewVisit('1');

        $this->assertSame(2, $this->countVisits());
        $this->assertSame(self::RESTRICTED, $this->fetchDeviceColumns(1));
    }

    /**
     * @dataProvider getSiteLists
     */
    public function testTheDeviceModelReportLeavesOutOnlySitesThatHaveNotOptedIn(string $sites): void
    {
        $this->enforcePolicy($this->idSite);
        $this->enforcePolicy($this->idSiteOther);

        $this->trackPageView('1');
        $this->tracker = $this->makeTracker($this->idSiteOther);
        $this->trackPageView('1');

        $this->assertSame(['Apple - iPhone'], $this->getModelLabels($sites));
    }

    public function getSiteLists(): iterable
    {
        yield 'list' => ['1,2'];
        yield 'all' => ['all'];
    }

    public function testTheDeviceModelReportShowsConsentedModelsAndGenericRows(): void
    {
        $this->enforcePolicy();

        $this->trackPageView('1');
        $this->forceNewVisit(null);

        $labels = $this->getModelLabels((string) $this->idSite);
        sort($labels);

        // visitors without consent appear with their generic device type
        $this->assertCount(2, $labels);
        $this->assertStringContainsString('Generic', $labels[0]);
        $this->assertSame('Apple - iPhone', $labels[1]);
    }

    /**
     * For one site, the report is listed, described in the metadata and answered by the API
     * together: unless the device model is withheld and the site does not measure consent. The
     * segment is kept unless the policy limits segments and no consented visit stores a model.
     *
     * @dataProvider getSiteStatesForReading
     */
    public function testForASingleSiteTheReportListingMetadataApiAndSegmentAgree(string $restriction, string $measurement): void
    {
        $this->applyRestriction($restriction);
        $this->applyMeasurement($measurement);

        $withholdsModel = in_array($restriction, ['policy', 'instance policy', 'model'], true);
        $limitsSegments = in_array($restriction, ['policy', 'instance policy', 'instance policy, model exempt'], true);
        $measured = in_array($measurement, ['site', 'instance'], true);

        $reportShown = !$withholdsModel || $measured;
        $segmentShown = !$limitsSegments || ($withholdsModel && $measured);

        $_GET['idSite'] = (string) $this->idSite;
        $this->assertSame($reportShown, (new GetModel())->isEnabled(), 'report listed');
        unset($_GET['idSite']);

        $this->assertSame($reportShown, $this->isModelInReportMetadata('idSite', $this->idSite), 'report metadata');
        $this->assertSame($reportShown, $this->doesTheApiAnswer((string) $this->idSite), 'API');
        $this->assertSame($segmentShown, in_array('deviceModel', $this->getSegmentNames((string) $this->idSite), true), 'segment');

        if ($limitsSegments) {
            // the policy limits other segments as well, and those stay hidden
            $this->assertNotContains('userId', $this->getSegmentNames((string) $this->idSite));
        }
    }

    public function getSiteStatesForReading(): iterable
    {
        $restrictions = ['none', 'policy', 'instance policy', 'instance policy, model exempt', 'model', 'versions'];
        $measurements = ['off', 'site', 'instance', 'site, cookieless forced'];

        foreach ($restrictions as $restriction) {
            foreach ($measurements as $measurement) {
                yield "$restriction / $measurement" => [$restriction, $measurement];
            }
        }
    }

    /**
     * Several sites, all of them, or no usable site, follow the instance-wide setting: deciding per
     * site would read, and where cold build, every site's tracker cache each time reports are
     * listed. Both sites here measure consent under the policy.
     *
     * @dataProvider getRequestedSitesForReportVisibility
     */
    public function testSeveralOrInvalidRequestedSitesFollowTheInstanceWideSetting($requested, bool $instancePolicy): void
    {
        $this->setConsentAwareAnalytics($this->idSiteOther, true);
        $this->enforcePolicy($this->idSite);
        $this->enforcePolicy($this->idSiteOther);
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, $instancePolicy);

        if (null !== $requested) {
            $_GET['idSite'] = $requested;
        }

        $this->assertSame(!$instancePolicy, (new GetModel())->isEnabled());
    }

    public function getRequestedSitesForReportVisibility(): iterable
    {
        foreach (['1,2', '1,1', 'all', 'abc', '1abc', '0', '-1', '', null] as $requested) {
            yield var_export($requested, true) . ', instance policy' => [$requested, true];
            yield var_export($requested, true) . ', no instance policy' => [$requested, false];
        }
    }

    /**
     * The segment is kept for a single site storing the device model for consented visits only.
     * Several sites are left as the policy has them, as for the report.
     */
    public function testTheDeviceModelSegmentIsKeptOnlyForASingleSite(): void
    {
        $this->setConsentAwareAnalytics($this->idSiteOther, true);
        $this->enforcePolicy($this->idSite);
        $this->enforcePolicy($this->idSiteOther);

        $this->assertContains('deviceModel', $this->getSegmentNames((string) $this->idSite));
        $this->assertContains('deviceModel', $this->getSegmentNames((string) $this->idSiteOther));
        $this->assertNotContains('deviceModel', $this->getSegmentNames($this->idSite . ',' . $this->idSiteOther));
        $this->assertNotContains('deviceModel', $this->getSegmentNames('all'));
    }

    /**
     * A site named in a parameter no access check covers keeps the segment only for a user who can
     * view it, so the segment list cannot tell anyone else whether that site measures consent.
     *
     * @dataProvider getViewersOfAnOptedInSite
     */
    public function testTheDeviceModelSegmentIgnoresASiteTheUserCannotView(bool $canView): void
    {
        $this->enforcePolicy($this->idSite);

        FakeAccess::$superUser = false;
        FakeAccess::$idSitesView = $canView ? [$this->idSite, $this->idSiteOther] : [$this->idSiteOther];
        $_GET['idsite'] = (string) $this->idSite;

        $segments = $this->getSegmentNames('');

        if ($canView) {
            $this->assertContains('deviceModel', $segments);
        } else {
            $this->assertNotContains('deviceModel', $segments);
        }
    }

    public function getViewersOfAnOptedInSite(): iterable
    {
        yield 'a user who can view the site' => [true];
        yield 'a user who cannot' => [false];
    }

    /**
     * Report metadata is asked for a site that need not be the one in the request, as when it is
     * requested with idSites rather than idSite.
     *
     * @dataProvider getReportMetadataRequests
     */
    public function testTheDeviceModelReportIsListedInTheMetadataOfASiteThatHasOptedIn(string $siteParameter, int $optedIn): void
    {
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, true);

        $listed = $this->isModelInReportMetadata($siteParameter, $optedIn ? $this->idSite : $this->idSiteOther);

        $this->assertSame((bool) $optedIn, $listed);
    }

    /**
     * The goal metrics are added to the report in the metadata of the site it is listed for, also
     * when that site is not the one in the request, as when scheduled reports are sent from the
     * command line.
     *
     * @dataProvider getReportMetadataRequests
     */
    public function testTheDeviceModelReportListedInTheMetadataHasGoalMetrics(string $siteParameter, int $optedIn): void
    {
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, true);

        $report = $this->getModelReportMetadata($siteParameter, $optedIn ? $this->idSite : $this->idSiteOther);

        if ($optedIn) {
            $this->assertNotNull($report);
            $this->assertArrayHasKey('nb_conversions', $report['metricsGoal'] ?? []);
        } else {
            $this->assertNull($report);
        }
    }

    /**
     * Listing the segments of a site that no longer exists does not fail, and the policy's limit
     * applies as it would to any site: there is no consented visit to segment by.
     */
    public function testTheSegmentsOfADeletedSiteFollowThePolicy(): void
    {
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, true);
        $idSiteDeleted = Fixture::createWebsite('2024-01-01 00:00:00', 0, 'Deleted', 'http://example.net');
        $this->setConsentAwareAnalytics($idSiteDeleted, true);
        Request::processRequest('SitesManager.deleteSite', ['idSite' => $idSiteDeleted]);
        Cache::deleteTrackerCache();

        $this->assertNotContains('deviceModel', $this->getSegmentNames((string) $idSiteDeleted));
        $this->assertContains('deviceModel', $this->getSegmentNames((string) $this->idSite));
    }

    public function getReportMetadataRequests(): iterable
    {
        yield 'idSite, opted in' => ['idSite', 1];
        yield 'idSites, opted in' => ['idSites', 1];
        yield 'idSite, not opted in' => ['idSite', 0];
        yield 'idSites, not opted in' => ['idSites', 0];
    }

    /**
     * Each text of both settings has a consent-aware variant, used exactly where the scope it
     * describes measures consent: a site measuring it, or the instance with it on for the
     * instance, which every site inherits.
     *
     * @dataProvider getWordingScopes
     */
    public function testTheComplianceTextsDescribeConsentWhereTheScopeMeasuresIt(string $measurement, string $scope, bool $consentAware): void
    {
        $this->applyMeasurement($measurement);
        $idSite = ['site' => $this->idSite, 'other site' => $this->idSiteOther, 'instance' => null][$scope];
        $suffix = $consentAware ? 'ConsentAware' : '';

        $texts = [
            'DevicesDetection_DeviceModelDetectionDisabledWhatItDoes' => DeviceModelDetectionDisabled::getWhatItDoes($idSite),
            'DevicesDetection_DeviceModelDetectionDisabledImpact' => DeviceModelDetectionDisabled::getImpact($idSite),
            'DevicesDetection_DeviceModelDetectionDisabledRequirementNote' => DeviceModelDetectionDisabled::getComplianceRequirementNote($idSite),
            'DevicesDetection_OnlyMajorVersionsSettingWhatItDoes' => OnlyMajorVersions::getWhatItDoes($idSite),
            'DevicesDetection_OnlyMajorVersionsSettingImpact' => OnlyMajorVersions::getImpact($idSite),
            'DevicesDetection_OnlyMajorVersionsSettingRequirementNote' => OnlyMajorVersions::getComplianceRequirementNote($idSite),
        ];

        foreach ($texts as $key => $text) {
            $this->assertSame($key . $suffix, $this->translationKey($text));
        }
    }

    public function getWordingScopes(): iterable
    {
        yield 'off, site' => ['off', 'site', false];
        yield 'off, instance' => ['off', 'instance', false];
        yield 'site, site' => ['site', 'site', true];
        yield 'site, other site' => ['site', 'other site', false];
        yield 'site, instance' => ['site', 'instance', false];
        yield 'instance, site' => ['instance', 'site', true];
        yield 'instance, other site' => ['instance', 'other site', true];
        yield 'instance, instance' => ['instance', 'instance', true];
    }

    /**
     * The compliance page lists each setting as the API describes it for the site.
     */
    public function testTheCompliancePageDescribesConsentOnlyForASiteThatHasOptedIn(): void
    {
        $featureFlags = Config::getInstance()->FeatureFlags;
        Config::getInstance()->FeatureFlags = ['GranularPrivacyCompliance_feature' => 'enabled'];

        try {
            $this->assertComplianceWording();
        } finally {
            Config::getInstance()->FeatureFlags = $featureFlags;
        }
    }

    private function assertComplianceWording(): void
    {
        $expected = [
            $this->idSite => 'ConsentAware',
            $this->idSiteOther => '',
        ];

        foreach ($expected as $idSite => $suffix) {
            $policy = Request::processRequest('PrivacyManager.getCompliancePolicySettings', [
                'idSite' => $idSite,
                'compliancePolicy' => 'cnil_v1',
            ]);

            $settings = array_column($policy['settings'], null, 'id');

            $model = $settings[DeviceModelDetectionDisabled::getPolicySettingId()];
            $versions = $settings[OnlyMajorVersions::getPolicySettingId()];

            $this->assertSame('DevicesDetection_DeviceModelDetectionDisabledWhatItDoes' . $suffix, $this->translationKey($model['whatItDoes']));
            $this->assertSame('DevicesDetection_DeviceModelDetectionDisabledImpact' . $suffix, $this->translationKey($model['impact']));
            $this->assertSame('DevicesDetection_OnlyMajorVersionsSettingWhatItDoes' . $suffix, $this->translationKey($versions['whatItDoes']));
            $this->assertSame('DevicesDetection_OnlyMajorVersionsSettingImpact' . $suffix, $this->translationKey($versions['impact']));

            $status = Request::processRequest('PrivacyManager.getComplianceStatus', [
                'idSite' => $idSite,
                'complianceType' => 'cnil_v1',
            ]);
            $notes = array_column($status['complianceRequirements'], 'notes', 'name');

            $this->assertSame(
                'DevicesDetection_DeviceModelDetectionDisabledRequirementNote' . $suffix,
                $this->translationKey($notes[DeviceModelDetectionDisabled::getTitle()])
            );
            $this->assertSame(
                'DevicesDetection_OnlyMajorVersionsSettingRequirementNote' . $suffix,
                $this->translationKey($notes[OnlyMajorVersions::getTitle()])
            );
        }
    }

    /**
     * A single site counts only where it exists and the user can view it, as for the screen
     * resolution report, so the listing neither throws nor tells anything about another site.
     */
    public function testTheDeviceModelReportIgnoresASiteThatDoesNotExistOrCannotBeViewed(): void
    {
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, true);
        Cache::deleteTrackerCache();

        $_GET['idSite'] = '999';
        $this->assertFalse((new GetModel())->isEnabled());

        FakeAccess::$superUser = false;
        FakeAccess::$idSitesView = [$this->idSiteOther];
        $_GET['idSite'] = (string) $this->idSite;
        $this->assertFalse((new GetModel())->isEnabled());

        FakeAccess::$idSitesView = [$this->idSiteOther, $this->idSite];
        $this->assertTrue((new GetModel())->isEnabled());
    }

    private function applyRestriction(string $restriction): void
    {
        switch ($restriction) {
            case 'policy':
                $this->enforcePolicy();
                break;
            case 'instance policy':
                PolicyManager::setPolicyActiveStatus(CnilPolicy::class, true);
                break;
            case 'instance policy, model exempt':
                PolicyManager::setPolicyActiveStatus(CnilPolicy::class, true);
                DeviceModelDetectionDisabled::setEnforced(false, $this->idSite);
                break;
            case 'model':
                DeviceModelDetectionDisabled::setEnforced(true, $this->idSite);
                break;
            case 'versions':
                OnlyMajorVersions::setEnforced(true, $this->idSite);
                break;
            case 'both':
                DeviceModelDetectionDisabled::setEnforced(true, $this->idSite);
                OnlyMajorVersions::setEnforced(true, $this->idSite);
                break;
        }

        Cache::deleteTrackerCache();
    }

    private function applyMeasurement(string $measurement): void
    {
        $this->setConsentAwareAnalytics($this->idSite, in_array($measurement, ['site', 'site, cookieless forced'], true));

        if ('instance' === $measurement) {
            ConsentAwareAnalyticsSetting::setEnabled(true);
        }

        if ('site, cookieless forced' === $measurement) {
            $this->setForcedCookielessTracking(true);
        }
    }

    /**
     * @return list<string>
     */
    private function columns(bool $modelWithheld, bool $versionsWithheld): array
    {
        return [
            $modelWithheld ? self::RESTRICTED[0] : self::FULL[0],
            $versionsWithheld ? self::RESTRICTED[1] : self::FULL[1],
            $versionsWithheld ? self::RESTRICTED[2] : self::FULL[2],
        ];
    }

    /**
     * @param list<array{0: list<string>, 1: string}> $expected each visit's device columns and consent, in order
     */
    private function assertVisits(array $expected): void
    {
        $this->assertSame(count($expected), $this->countVisits(), 'visits');

        foreach ($expected as $offset => [$columns, $consent]) {
            $this->assertSame($columns, $this->fetchDeviceColumns($offset), "visit $offset device");
            $this->assertSame($consent, (string) $this->fetchVisitColumn('consent', $offset), "visit $offset consent");
        }
    }

    private function trackAction(string $kind, ?string $consent, string $page): void
    {
        if ('ping' === $kind) {
            $this->ping($consent, $page);
            return;
        }

        $idGoal = 'goal' === $kind ? $this->addManualGoal() : 0;

        $this->prepareRequest($consent, $page);

        switch ($kind) {
            case 'event':
                $response = $this->tracker->doTrackEvent('Consent', 'Given');
                break;
            case 'download':
                $response = $this->tracker->doTrackAction('http://example.com/file.pdf', 'download');
                break;
            case 'outlink':
                $response = $this->tracker->doTrackAction('http://example.org/out', 'link');
                break;
            case 'site search':
                $response = $this->tracker->doTrackSiteSearch('consent');
                break;
            case 'content impression':
                $response = $this->tracker->doTrackContentImpression('Banner', 'Consent', 'http://example.org');
                break;
            default:
                $response = $this->tracker->doTrackGoal($idGoal);
        }

        Fixture::checkResponse($response);
    }

    private function addManualGoal(): int
    {
        return (int) Request::processRequest('Goals.addGoal', [
            'idSite' => $this->idSite,
            'name' => 'Consent',
            'matchAttribute' => 'manually',
            'pattern' => 'x',
            'patternType' => 'contains',
        ]);
    }

    private function queuePageView(?string $consent, string $page): void
    {
        // the tracker forgets the user agent after queueing each request
        $this->tracker->setUserAgent(self::IPHONE);
        $this->prepareRequest($consent, $page);
        $this->tracker->doTrackPageView(ucfirst($page));
    }

    private function isModelInReportMetadata(string $siteParameter, int $idSite): bool
    {
        return null !== $this->getModelReportMetadata($siteParameter, $idSite);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getModelReportMetadata(string $siteParameter, int $idSite): ?array
    {
        $reports = Request::processRequest('API.getReportMetadata', [
            $siteParameter => (string) $idSite,
            'period' => 'day',
            'date' => $this->testDate->toString(),
        ]);

        foreach ($reports as $report) {
            if ('DevicesDetection' === $report['module'] && 'getModel' === $report['action']) {
                return $report;
            }
        }

        return null;
    }

    private function doesTheApiAnswer(string $idSite): bool
    {
        try {
            $this->getModelLabels($idSite);
        } catch (\Exception $e) {
            if (false === strpos($e->getMessage(), 'DeviceModelReportDisabledByCompliancePolicy')) {
                throw $e;
            }

            return false;
        }

        return true;
    }

    private function translationKey(string $text): string
    {
        $translations = json_decode(
            (string) file_get_contents(PIWIK_INCLUDE_PATH . '/plugins/DevicesDetection/lang/en.json'),
            true
        )['DevicesDetection'];

        $key = array_search($text, $translations, true);

        return false === $key ? $text : 'DevicesDetection_' . $key;
    }

    private function enforcePolicy(?int $idSite = null): void
    {
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, true, $idSite ?? $this->idSite);
    }

    private function setConsentAwareAnalytics(int $idSite, bool $enabled): void
    {
        $measurable = ConsentAwareAnalyticsSetting::getMeasurableSetting($idSite);
        $measurable->setValue($enabled);
        $measurable->save();

        Cache::deleteTrackerCache();
    }

    private function setForcedCookielessTracking(bool $enabled): void
    {
        $config = new PrivacyManagerConfig();
        $config->forceCookielessTracking = $enabled;

        Cache::deleteTrackerCache();
    }

    private function makeTracker(int $idSite): \MatomoTracker
    {
        $tracker = Fixture::getTracker($idSite, $this->testDate->getDatetime(), $defaultInit = true, $useLocal = false);
        $tracker->setUrlReferrer('');
        $tracker->setUserAgent(self::IPHONE);

        return $tracker;
    }

    /**
     * A different device reported through client hints, which do not change the visitor's
     * configuration id, so the request is still recorded against the same visit.
     */
    private function setClientHintsForDifferentDevice(): void
    {
        $this->tracker->setClientHints('Pixel 8', 'Android', '14.0.0', '"Google Chrome";v="120"', '120.0.6099.144');
    }

    private function setWindows11ClientHints(): void
    {
        $this->tracker->setClientHints('', 'Windows', '15.0.0', '"Google Chrome";v="120.0.6099.71"', '120.0.6099.71');
    }

    private function ping(?string $consent, string $page): void
    {
        $this->prepareRequest($consent, $page);
        Fixture::checkResponse($this->tracker->doPing());
    }

    private function trackPageView(?string $consent, string $page = 'landing'): void
    {
        $this->prepareRequest($consent, $page);
        Fixture::checkResponse($this->tracker->doTrackPageView(ucfirst($page)));
    }

    private function forceNewVisit(?string $consent): void
    {
        $this->prepareRequest($consent, 'forced');
        $this->tracker->setCustomTrackingParameter('new_visit', '1');
        Fixture::checkResponse($this->tracker->doTrackPageView('Forced'));
    }

    private function prepareRequest(?string $consent, string $page): void
    {
        $this->testDate = $this->testDate->addPeriod(1, 'minute');
        $this->tracker->setForceVisitDateTime($this->testDate->getDatetime());
        $this->tracker->clearCustomTrackingParameters();

        if (null !== $consent) {
            $this->tracker->setCustomTrackingParameter('consent', $consent);
        }

        $this->tracker->setUrl('http://example.com/' . $page);
    }

    /**
     * @return list<string>
     */
    private function getModelLabels(string $idSite): array
    {
        /** @var DataTable|DataTable\Map $report */
        $report = Request::processRequest('DevicesDetection.getModel', [
            'idSite' => $idSite,
            'period' => 'day',
            'date' => $this->testDate->toString(),
            'flat' => '1',
        ]);

        return array_values($report->getColumn('label'));
    }

    /**
     * @return list<string>
     */
    private function getSegmentNames(string $idSites): array
    {
        $segments = Request::processRequest('API.getSegmentsMetadata', ['idSites' => $idSites]);

        return array_column($segments, 'segment');
    }

    /**
     * @return list<string>
     */
    private function fetchDeviceColumns(int $offset = 0): array
    {
        return [
            (string) $this->fetchVisitColumn('config_device_model', $offset),
            (string) $this->fetchVisitColumn('config_browser_version', $offset),
            (string) $this->fetchVisitColumn('config_os_version', $offset),
        ];
    }

    private function fetchVisitColumn(string $column, int $offset = 0)
    {
        return Db::fetchOne(
            'SELECT `' . $column . '` FROM ' . Common::prefixTable('log_visit')
            . ' WHERE idsite = ? ORDER BY idvisit ASC LIMIT 1 OFFSET ' . $offset,
            [$this->idSite]
        );
    }

    /**
     * @return list<string>
     */
    private function fetchConversionModels(): array
    {
        $rows = Db::fetchAll(
            'SELECT config_device_model FROM ' . Common::prefixTable('log_conversion')
            . ' WHERE idsite = ? ORDER BY server_time ASC',
            [$this->idSite]
        );

        return array_map('strval', array_column($rows, 'config_device_model'));
    }

    private function countVisits(): int
    {
        return (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . Common::prefixTable('log_visit') . ' WHERE idsite = ?',
            [$this->idSite]
        );
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
        ];
    }

    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);
        $fixture->createSuperUser = true;
    }
}
