<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\UserCountry\tests\Integration;

use Piwik\Common;
use Piwik\Date;
use Piwik\Db;
use Piwik\Plugins\PrivacyManager\Config as PrivacyManagerConfig;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Plugins\UserCountry\LocationProvider;
use Piwik\Policy\CnilPolicy;
use Piwik\Policy\PolicyManager;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\LocationProvider as MockLocationProvider;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Cache as TrackerCache;
use Matomo\Network\IPUtils;

/**
 * The location stored for a visit follows the IP it is detected from. Where consent arrives on
 * the page the visit arrived on and the visit's IP is written again, the location follows that
 * IP too, as it would have had consent come first; everywhere else an existing visit keeps the
 * location it started with.
 *
 * Each IP, full or masked, has a location of its own here, so the stored city names the IP it
 * was detected from.
 *
 * @group UserCountry
 * @group Plugins
 */
class LocationConsentTest extends IntegrationTestCase
{
    private const IP = '192.168.10.20';
    private const OTHER_IP = '10.20.30.40';

    private const LOCATIONS = [
        '192.168.10.20' => ['Full city', 'fr'],
        '192.168.10.0' => ['Partly masked city', 'be'],
        '192.168.0.0' => ['Masked city', 'de'],
        '10.20.30.40' => ['Other full city', 'it'],
        '10.20.0.0' => ['Other masked city', 'at'],
        // a location database that knows only the country of the full IP, as city databases often do
        '172.16.5.6' => [null, 'es'],
        '172.16.0.0' => ['Third masked city', 'pt'],
    ];

    /** @var int */
    private $idSite;

    /** @var Date */
    private $testDate;

    /** @var \MatomoTracker */
    private $tracker;

    /** @var LocationProvider[]|null */
    private $previousProviders;

    public function setUp(): void
    {
        parent::setUp();

        $this->previousProviders = LocationProvider::$providers;

        $locations = self::LOCATIONS;
        $provider = new class ($locations) extends MockLocationProvider {
            /** @var array<string, array{0: string, 1: string}> */
            private $byIp;

            public function __construct(array $byIp)
            {
                $this->byIp = $byIp;
            }

            public function getLocation($info)
            {
                [$city, $country] = $this->byIp[$info['ip']] ?? ['Unknown city', 'xx'];

                if (null === $city) {
                    return [LocationProvider::COUNTRY_CODE_KEY => $country];
                }

                return [
                    LocationProvider::CITY_NAME_KEY => $city,
                    LocationProvider::COUNTRY_CODE_KEY => $country,
                    LocationProvider::REGION_CODE_KEY => strtoupper($country),
                    LocationProvider::LATITUDE_KEY => 10 + array_search($info['ip'], array_keys($this->byIp), true),
                    LocationProvider::LONGITUDE_KEY => 20,
                ];
            }
        };
        LocationProvider::$providers = [$provider];
        LocationProvider::setCurrentProvider(MockLocationProvider::ID);

        $this->idSite = Fixture::createWebsite('2024-01-01 00:00:00', 0, 'Location consent', 'http://example.com');
        $this->testDate = Date::factory('2024-01-02 10:00:00');
        $this->tracker = Fixture::getTracker($this->idSite, $this->testDate->getDatetime(), $defaultInit = true, $useLocal = true);
        $this->tracker->setUrlReferrer('');
    }

    public function tearDown(): void
    {
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, false, $this->idSite);
        $config = new PrivacyManagerConfig();
        $config->useAnonymizedIpForVisitEnrichment = false;
        TrackerCache::deleteTrackerCache();
        LocationProvider::$providers = $this->previousProviders;

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: bool, 1: ?string, 2: string, 3: string}>
     */
    public function getNewVisitCases(): iterable
    {
        // location detected from the stored IP, consent, stored IP, city
        yield 'without consent, from the masked IP' => [true, null, '192.168.0.0', 'Masked city'];
        yield 'with consent, from the full IP' => [true, '1', self::IP, 'Full city'];
        yield 'without consent, from the request IP' => [false, null, '192.168.0.0', 'Full city'];
        yield 'with consent, from the request IP' => [false, '1', self::IP, 'Full city'];
    }

    /**
     * A visit that starts with consent has its location detected from the IP consent lifts the
     * anonymisation of, where the location is detected from the stored IP at all.
     *
     * @dataProvider getNewVisitCases
     */
    public function testANewVisitIsLocatedFromTheIpItIsStoredWith(
        bool $useStoredIp,
        ?string $consent,
        string $expectedIp,
        string $expectedCity
    ): void {
        $this->configureSite($policy = true, $optedIn = true, $adminAnonymises = false, $useStoredIp);

        $this->trackPageView($consent, 'landing', self::IP);

        $this->assertVisits([[$expectedIp, $expectedCity]]);
    }

    /**
     * @return iterable<string, array{0: bool, 1: bool, 2: bool, 3: bool, 4: ?string, 5: string, 6: string, 7: string}>
     */
    public function getArrivalPageCases(): iterable
    {
        // policy, opted in, admin's anonymisation, located from the stored IP, consent on the
        // second request, its IP, stored IP, city
        yield 'consent on the arrival page locates the visit from its full IP' => [true, true, false, true, '1', self::IP, self::IP, 'Full city'];
        yield 'consent from another address keeps the masked IP and the location' => [true, true, false, true, '1', self::OTHER_IP, '192.168.0.0', 'Masked city'];
        yield '... only as far as the admin\'s own mask' => [true, true, true, true, '1', self::IP, '192.168.0.0', 'Masked city'];
        yield 'located from the request IP, the location already came from the full IP' => [true, true, false, false, '1', self::IP, self::IP, 'Full city'];
        yield 'located from the request IP, consent from another address keeps the location' => [true, true, false, false, '1', self::OTHER_IP, '192.168.0.0', 'Full city'];
        yield 'a second request without consent keeps the location' => [true, true, false, true, null, self::OTHER_IP, '192.168.0.0', 'Masked city'];
        yield 'a site that has not opted in keeps the location' => [true, false, false, true, '1', self::OTHER_IP, '192.168.0.0', 'Masked city'];
        yield 'with no policy, consent has nothing to lift and the location stays' => [false, true, true, true, '1', self::OTHER_IP, '192.168.0.0', 'Masked city'];
        yield 'consent lifting nothing about the IP keeps the IP and location' => [true, true, true, true, '1', self::OTHER_IP, '192.168.0.0', 'Masked city'];

        // located from the request IP, as by default, an existing visit keeps the location its
        // first request was located at, whatever address later requests come from
        yield 'from the request IP, a second request without consent keeps the location' => [true, true, false, false, null, self::OTHER_IP, '192.168.0.0', 'Full city'];
        yield 'from the request IP, a site that has not opted in keeps the location' => [true, false, false, false, '1', self::OTHER_IP, '192.168.0.0', 'Full city'];
        yield 'from the request IP, with no policy the location stays' => [false, true, true, false, '1', self::OTHER_IP, '192.168.0.0', 'Full city'];
        yield 'from the request IP, consent lifting nothing about the IP keeps the location' => [true, true, true, false, '1', self::OTHER_IP, '192.168.0.0', 'Full city'];
    }

    /**
     * Consent given on the page the visit arrived on continues the visit, and the location
     * follows the IP written for it then. Nothing else changes the location of an existing visit.
     *
     * @dataProvider getArrivalPageCases
     */
    public function testConsentOnTheArrivalPageLocatesTheVisitAgainFromItsNewIp(
        bool $policy,
        bool $optedIn,
        bool $adminAnonymises,
        bool $useStoredIp,
        ?string $consent,
        string $secondIp,
        string $expectedIp,
        string $expectedCity
    ): void {
        $this->configureSite($policy, $optedIn, $adminAnonymises, $useStoredIp);

        $this->trackPageView(null, 'landing', self::IP);
        $this->assertVisits([['192.168.0.0', $useStoredIp ? 'Masked city' : 'Full city']], 'precondition');

        $this->trackPageView($consent, 'landing', $secondIp);

        $this->assertVisits([[$expectedIp, $expectedCity]]);
    }

    /**
     * Only the request bringing consent into the visit locates it again. A later request in the
     * consented visit, from another address, leaves the location alone.
     */
    public function testALaterRequestInAConsentedVisitKeepsItsLocation(): void
    {
        $this->configureSite($policy = true, $optedIn = true, $adminAnonymises = false, $useStoredIp = false);

        $this->trackPageView(null, 'landing', self::IP);
        $this->trackPageView('1', 'landing', self::IP);
        $this->trackPageView('1', 'landing', self::OTHER_IP);

        $this->assertVisits([[self::IP, 'Full city']]);
    }

    /**
     * Consent given once the visitor moved on starts a visit of its own, located from the full
     * IP; the visit before it keeps the location it was measured with.
     */
    public function testConsentAfterNavigatingLocatesOnlyTheVisitItStarts(): void
    {
        $this->configureSite($policy = true, $optedIn = true, $adminAnonymises = false, $useStoredIp = true);

        $this->trackPageView(null, 'landing', self::IP);
        $this->trackPageView('1', 'other', self::IP);

        $this->assertVisits([['192.168.0.0', 'Masked city'], [self::IP, 'Full city']]);
    }

    /**
     * @return iterable<string, array{0: ?string}>
     */
    public function getCountryOnlyCases(): iterable
    {
        yield 'consent on the arrival page' => [null];
        yield 'consent from the first request' => ['1'];
    }

    /**
     * Where the location database knows only the country of the IP consent brings into a visit,
     * the rest of the location detected from the masked IP is not kept alongside it: the visit is
     * located as one that started with consent would be, and does not mix two locations.
     *
     * @dataProvider getCountryOnlyCases
     */
    public function testAVisitLocatedAgainKeepsNothingOfTheLocationItReplaced(?string $firstConsent): void
    {
        $this->configureSite($policy = true, $optedIn = true, $adminAnonymises = false, $useStoredIp = true);

        $this->trackPageView($firstConsent, 'landing', '172.16.5.6');
        $this->trackPageView('1', 'landing', '172.16.5.6');

        $row = Db::fetchRow(
            'SELECT location_ip, location_country, location_region, location_city, location_latitude, location_longitude FROM '
            . Common::prefixTable('log_visit') . ' WHERE idsite = ?',
            [$this->idSite]
        );

        $this->assertSame('172.16.5.6', IPUtils::binaryToStringIP($row['location_ip']));
        $this->assertSame(
            ['es', null, null, null, null],
            [$row['location_country'], $row['location_region'], $row['location_city'], $row['location_latitude'], $row['location_longitude']]
        );
    }

    /**
     * A location set through the tracking API on the request bringing consent takes precedence
     * over the one detected.
     */
    public function testALocationSetThroughTheTrackingApiStillWins(): void
    {
        $this->configureSite($policy = true, $optedIn = true, $adminAnonymises = false, $useStoredIp = true);

        $this->trackPageView(null, 'landing', self::IP);

        $this->prepareRequest('1', 'landing', self::IP);
        $this->tracker->setCity('Given city');
        Fixture::checkResponse($this->tracker->doTrackPageView('Landing'));

        $this->assertVisits([[self::IP, 'Given city']]);
    }

    /**
     * @return iterable<string, array{0: bool, 1: string}>
     */
    public function getEarlierApiLocationCases(): iterable
    {
        // located from the stored IP, city
        yield 'located from the stored IP, it is replaced by the one detected from the new IP' => [true, 'Full city'];
        // the location detected when the visit started already came from the full IP, so there
        // is nothing to detect again
        yield 'located from the request IP, it is kept' => [false, 'Given city'];
    }

    /**
     * A location set through the tracking API on an earlier request of the visit is replaced by
     * the one detected from the IP consent brings into it, where the location is detected from
     * the stored IP, as the IP it went with is.
     *
     * @dataProvider getEarlierApiLocationCases
     */
    public function testALocationSetThroughTheTrackingApiEarlierInTheVisit(bool $useStoredIp, string $expectedCity): void
    {
        $this->configureSite($policy = true, $optedIn = true, $adminAnonymises = false, $useStoredIp);

        $this->prepareRequest(null, 'landing', self::IP);
        $this->tracker->setCity('Given city');
        Fixture::checkResponse($this->tracker->doTrackPageView('Landing'));
        $this->assertVisits([['192.168.0.0', 'Given city']], 'precondition');

        $this->trackPageView('1', 'landing', self::IP);

        $this->assertVisits([[self::IP, $expectedCity]]);
    }

    private function configureSite(bool $policy, bool $optedIn, bool $adminAnonymises, bool $useStoredIp): void
    {
        $siteConfig = new PrivacyManagerConfig($this->idSite);
        $siteConfig->ipAnonymizerEnabled = $adminAnonymises;
        $siteConfig->ipAddressMaskLength = 2;

        $globalConfig = new PrivacyManagerConfig();
        $globalConfig->useAnonymizedIpForVisitEnrichment = $useStoredIp;

        ConsentAwareAnalytics::setEnabled($optedIn, $this->idSite);
        PolicyManager::setPolicyActiveStatus(CnilPolicy::class, $policy, $this->idSite);
        TrackerCache::deleteTrackerCache();
    }

    private function trackPageView(?string $consent, string $page, string $ip): void
    {
        $this->prepareRequest($consent, $page, $ip);

        Fixture::checkResponse($this->tracker->doTrackPageView(ucfirst($page)));
    }

    private function prepareRequest(?string $consent, string $page, string $ip): void
    {
        $this->testDate = $this->testDate->addPeriod(1, 'minute');
        $this->tracker->setForceVisitDateTime($this->testDate->getDatetime());
        $this->tracker->clearCustomTrackingParameters();
        // the tracker sends a city it was given again on every request until it is cleared
        $this->tracker->setCity('');
        $this->tracker->setIp($ip);

        if (null !== $consent) {
            $this->tracker->setCustomTrackingParameter('consent', $consent);
        }

        $this->tracker->setUrl('http://example.com/' . $page);
    }

    /**
     * @param list<array{0: string, 1: string}> $expected each visit's IP and city, in order
     */
    private function assertVisits(array $expected, string $message = ''): void
    {
        $rows = Db::fetchAll(
            'SELECT location_ip, location_city, location_country, location_region, location_latitude FROM '
            . Common::prefixTable('log_visit') . ' WHERE idsite = ? ORDER BY idvisit ASC',
            [$this->idSite]
        );

        $countryByCity = array_column(self::LOCATIONS, 1, 0);
        // the mock gives each IP a latitude of its own, see setUp()
        $latitudeByCity = [];
        foreach (array_values(self::LOCATIONS) as $index => [$city]) {
            $latitudeByCity[$city] = 10 + $index;
        }

        $actual = [];
        foreach ($rows as $row) {
            $city = $row['location_city'];
            $actual[] = [IPUtils::binaryToStringIP($row['location_ip']), $city];

            // the other location columns follow the same IP as the city
            if (isset($countryByCity[$city])) {
                $this->assertSame($countryByCity[$city], $row['location_country'], $message . ' country of ' . $city);
                $this->assertSame(strtoupper($countryByCity[$city]), $row['location_region'], $message . ' region of ' . $city);
                $this->assertEquals($latitudeByCity[$city], (float) $row['location_latitude'], $message . ' latitude of ' . $city);
            }
        }

        $this->assertSame($expected, $actual, $message);
    }

    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);
        $fixture->createSuperUser = true;
    }
}
