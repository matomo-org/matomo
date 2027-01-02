<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Live\tests\Integration;

use Piwik\API\Request;
use Piwik\Common;
use Piwik\DataTable;
use Piwik\Date;
use Piwik\Db;
use Piwik\DI;
use Piwik\FrontController;
use Piwik\Piwik;
use Piwik\Plugins\Live\API;
use Piwik\Plugins\Live\Live;
use Piwik\Plugins\CoreHome\Columns\Consent;
use Piwik\Plugins\CoreHome\Columns\VisitGoalBuyer;
use Piwik\Plugins\Ecommerce\Widgets\GetEcommerceLog;
use Piwik\Plugins\UserCountryMap\Widgets\GetRealtimeMap;
use Piwik\Widget\WidgetConfig;
use Piwik\Plugins\Live\MeasurableSettings;
use Piwik\Plugins\Live\Model;
use Piwik\Plugins\Live\SystemSettings;
use Piwik\Plugins\Live\VisitorProfile;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Policy\PolicyEnforcementBypass;
use Piwik\Policy\CnilPolicy;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * On a website whose compliance policy disables the visits log, the visits log and the visitor profile only show
 * the visits of visitors who gave consent.
 *
 * @group Live
 * @group ConsentedVisitsTest
 * @group Plugins
 */
class ConsentedVisitsTest extends IntegrationTestCase
{
    private const FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:120.0) Gecko/20100101 Firefox/120.0';
    private const SAFARI = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_1) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1 Safari/605.1.15';
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    /**
     * Site under the CNIL policy.
     */
    private int $policySite;

    /**
     * Site without any policy.
     */
    private int $otherSite;

    /**
     * Site whose Live queries cover the other site and the policy site, as the queries of a Roll-Up cover its child
     * sites. Created by the tests that need it.
     */
    private int $rollUpSite = 0;

    /**
     * Visit ids keyed by "<site>:<user>:<consent>".
     *
     * @var array<string, int>
     */
    private array $visits = [];

    private Date $time;

    public function setUp(): void
    {
        parent::setUp();

        FakeAccess::$superUser = true;
        Fixture::createSuperUser();
        Fixture::loadAllTranslations();

        $this->policySite = Fixture::createWebsite('2020-01-01 00:00:00');
        $this->otherSite = Fixture::createWebsite('2020-01-01 00:00:00');
        $this->time = Date::factory('2024-03-01 00:00:00');

        // alice browses with Firefox and bob with Chrome; carol never consents. Each visitor first visits without
        // any stored decision, then refuses, then consents, so their first visit is not a consented one
        $users = ['alice' => self::FIREFOX, 'bob' => self::CHROME, 'carol' => self::CHROME];
        foreach (['policy' => $this->policySite, 'other' => $this->otherSite] as $siteKey => $idSite) {
            foreach ($users as $userId => $userAgent) {
                $consents = $userId === 'carol' ? ['none' => null, '0' => 0] : ['none' => null, '0' => 0, '1' => 1];
                foreach ($consents as $consentKey => $consent) {
                    $this->visits["$siteKey:$userId:$consentKey"] = $this->trackVisit($idSite, $userId, $userAgent, $consent);
                }
            }
        }

        // the visits are tracked first, as the policy discards the user id while tracking
        CnilPolicy::setActiveStatus($this->policySite, true);
        ConsentAwareAnalytics::setEnabled(true, $this->policySite);
        Fixture::clearInMemoryCaches();
    }

    public function tearDown(): void
    {
        FakeAccess::$superUser = true;
        CnilPolicy::setActiveStatus(null, false);
        CnilPolicy::setActiveStatus($this->policySite, false);
        Fixture::resetTranslations();

        parent::tearDown();
    }

    public function testTheVisitsLogOfThePolicySiteIsLimitedToConsentedVisits(): void
    {
        $this->assertTrue(Live::isVisitorLogLimitedToConsentedVisits($this->policySite));
        $this->assertTrue(Live::isVisitorLogAvailable($this->policySite));
        $this->assertTrue(Live::isVisitorProfileAvailable($this->policySite));
        $this->assertFalse(Live::isVisitorLogEnabled($this->policySite));
        $this->assertFalse(Live::isVisitorProfileEnabled($this->policySite));

        $this->assertFalse(Live::isVisitorLogLimitedToConsentedVisits($this->otherSite));
    }

    public function testTheVisitsLogOfThePolicySiteStaysHiddenWithoutConsentAwareAnalytics(): void
    {
        ConsentAwareAnalytics::setEnabled(false, $this->policySite);
        Fixture::clearInMemoryCaches();

        // no visit holds consent without it, so the visits log, the visitor profile and the widgets built on them
        // stay hidden, as on a site whose policy disables the visits log
        $this->assertFalse(Live::isVisitorLogAvailable($this->policySite));
        $this->assertFalse(Live::isVisitorProfileAvailable($this->policySite));
        $this->assertFalse($this->isWidgetEnabled(GetRealtimeMap::class, $this->policySite));

        // while the visits that are read anyway, for example by the GDPR tools, are still limited to consented ones
        $this->assertTrue(Live::isVisitorLogLimitedToConsentedVisits($this->policySite));
        $model = new Model();
        $this->assertSame(
            ['log_visit.consent = ?', [Consent::CONSENTED]],
            $model->getConsentedVisitsOnlyCondition([$this->policySite])
        );

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Visits log is deactivated');

        API::getInstance()->getLastVisitsDetails($this->policySite, 'day', '2024-03-01');
    }

    public function testTheVisitsLogOfThePolicySiteIsShownWhenConsentAwareAnalyticsIsOnForAllWebsites(): void
    {
        ConsentAwareAnalytics::setEnabled(false, $this->policySite);
        ConsentAwareAnalytics::setEnabled(true);
        Fixture::clearInMemoryCaches();

        try {
            $this->assertTrue(Live::isVisitorLogAvailable($this->policySite));
            $this->assertTrue(Live::isVisitorProfileAvailable($this->policySite));
        } finally {
            ConsentAwareAnalytics::setEnabled(false);
        }
    }

    /**
     * @dataProvider getSegmentsOfThePolicySite
     *
     * @param string[] $expectedVisits
     */
    public function testGetLastVisitsDetailsOnlyReturnsConsentedVisitsOnThePolicySite(string $segment, array $expectedVisits): void
    {
        $this->assertSame($this->getVisitIds($expectedVisits), $this->getLastVisitIds($this->policySite, $segment));
    }

    /**
     * @return iterable<string, array{0: string, 1: string[]}>
     */
    public function getSegmentsOfThePolicySite(): iterable
    {
        yield 'no segment' => ['', ['policy:alice:1', 'policy:bob:1']];
        yield 'segment of the caller' => ['browserCode==FF', ['policy:alice:1']];
        yield 'or segment holding the consent condition' => ['consentState==consented,browserCode==FF', ['policy:alice:1', 'policy:bob:1']];
        yield 'segment asking for refused visits' => ['consentState==refused', []];
        yield 'segment asking for visits without consent' => ['consentState!=consented', []];
    }

    public function testGetLastVisitsDetailsReturnsNoVisitWithoutErrorWhenThePolicySiteHasNoConsentedVisit(): void
    {
        $visits = API::getInstance()->getLastVisitsDetails($this->policySite, 'day', '2024-03-01', 'browserCode==FF;consentState==refused');

        $this->assertSame(0, $visits->getRowsCount());
    }

    public function testGetLastVisitsDetailsReturnsEveryVisitOnASiteWithoutPolicy(): void
    {
        $this->assertSame(
            $this->getVisitIds([
                'other:alice:none', 'other:alice:0', 'other:alice:1',
                'other:bob:none', 'other:bob:0', 'other:bob:1',
                'other:carol:none', 'other:carol:0',
            ]),
            $this->getLastVisitIds($this->otherSite)
        );
    }

    public function testGetLastVisitsDetailsOnlyReturnsTheConsentedVisitsOfThePolicySiteInARequestForSeveralSites(): void
    {
        $this->assertSame(
            $this->getVisitIds([
                'policy:alice:1', 'policy:bob:1',
                'other:alice:none', 'other:alice:0', 'other:alice:1',
                'other:bob:none', 'other:bob:0', 'other:bob:1',
                'other:carol:none', 'other:carol:0',
            ]),
            $this->getLastVisitIds($this->policySite . ',' . $this->otherSite)
        );
    }

    public function testGetLastVisitsDetailsSkipsThePolicySiteWithoutConsentAwareAnalyticsInARequestForSeveralSites(): void
    {
        ConsentAwareAnalytics::setEnabled(false, $this->policySite);
        Fixture::clearInMemoryCaches();

        $visits = API::getInstance()->getLastVisitsDetails($this->policySite . ',' . $this->otherSite, 'day', '2024-03-01');
        $visits->applyQueuedFilters();

        $this->assertSame([$this->otherSite], array_values(array_unique($visits->getColumn('idSite'))));
    }

    public function testEachVisitTellsItsConsentState(): void
    {
        $visits = API::getInstance()->getLastVisitsDetails($this->otherSite, 'day', '2024-03-01', 'browserCode==FF');
        $visits->applyQueuedFilters();

        $statesByVisit = array_combine($visits->getColumn('idVisit'), $visits->getColumn('consentState'));
        ksort($statesByVisit);

        // a visit without consent has no consent state, whatever it holds, as a refusal is not recorded
        $this->assertSame([
            $this->visits['other:alice:none'] => false,
            $this->visits['other:alice:0'] => false,
            $this->visits['other:alice:1'] => 'consented',
        ], $statesByVisit);
    }

    public function testGetVisitorProfileOnlyHoldsTheConsentedVisitsOfTheVisitor(): void
    {
        $profile = API::getInstance()->getVisitorProfile($this->policySite, $this->getVisitorId('alice'));

        $this->assertSame([$this->visits['policy:alice:1']], $profile['lastVisits']->getColumn('idVisit'));
        $this->assertSame(1, $profile['totalVisits']);
    }

    public function testTheAdjacentVisitorsInTheProfileAreConsentedOnesOnThePolicySite(): void
    {
        // bob visited between alice, who consented, and carol, who did not: carol would be his neighbour
        // if the visitors without consent were not left out
        $profile = API::getInstance()->getVisitorProfile($this->policySite, $this->getVisitorId('bob'));

        $this->assertSame($this->getVisitorId('alice'), $profile['nextVisitorId']);
        $this->assertFalse($profile['previousVisitorId']);
    }

    public function testGetVisitorProfileIsEmptyForAVisitorWhoNeverConsented(): void
    {
        $this->assertSame([], API::getInstance()->getVisitorProfile($this->policySite, $this->getVisitorId('carol')));
    }

    public function testGetMostRecentVisitorIdReturnsTheMostRecentConsentedVisitor(): void
    {
        // carol visited last, without consent
        $this->assertSame($this->getVisitorId('bob'), API::getInstance()->getMostRecentVisitorId($this->policySite));
    }

    public function testGetFirstVisitForVisitorIdReturnsTheFirstConsentedVisit(): void
    {
        $firstVisit = API::getInstance()->getFirstVisitForVisitorId($this->policySite, $this->getVisitorId('alice'));
        $firstVisit->applyQueuedFilters();

        $this->assertSame([$this->visits['policy:alice:1']], $firstVisit->getColumn('idVisit'));
    }

    public function testTheVisitsLogSettingOfThePolicySiteStillDisablesTheVisitsLog(): void
    {
        $settings = new MeasurableSettings($this->policySite);
        $settings->disableVisitorLog->setValue(true);
        $settings->save();
        Fixture::clearInMemoryCaches();

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Visits log is deactivated in website settings');

        API::getInstance()->getLastVisitsDetails($this->policySite, 'day', '2024-03-01');
    }

    public function testTheVisitorProfileSettingOfThePolicySiteStillDisablesTheVisitorProfile(): void
    {
        $settings = new MeasurableSettings($this->policySite);
        $settings->disableVisitorProfile->setValue(true);
        $settings->save();
        Fixture::clearInMemoryCaches();

        // the visits log still lists the consented visits
        $this->assertSame($this->getVisitIds(['policy:alice:1', 'policy:bob:1']), $this->getLastVisitIds($this->policySite));

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Visitor profile is deactivated in website settings');

        API::getInstance()->getVisitorProfile($this->policySite, $this->getVisitorId('alice'));
    }

    public function testTheVisitsLogOfThePolicySiteTellsTheSegmentsItCannotFilterBy(): void
    {
        $this->assertSame([], $this->getUnavailableSegmentsGlobal($this->otherSite));

        // userId and visitorId, plus the segments the policy removes by limiting segments
        $segments = $this->getUnavailableSegmentsGlobal($this->policySite);
        $this->assertSame(['userId', 'visitorId'], array_slice($segments, 0, 2));
        $this->assertContains('visitIp', $segments);
        $this->assertNotContains('browserCode', $segments);
    }

    public function testTheProfileGlobalsTellEnabledForEveryVisitorApartFromAvailableForConsentedOnes(): void
    {
        // the profile cannot open for every visitor of the policy site, so the actions offered on every row of a
        // report, such as the User ID one, must not show, while the visits log can still open consented visitors
        $this->assertFalse($this->getJsGlobal($this->policySite, 'visitorProfileEnabled'));
        $this->assertTrue($this->getJsGlobal($this->policySite, 'visitorProfileAvailable'));

        $this->assertTrue($this->getJsGlobal($this->otherSite, 'visitorProfileEnabled'));
        $this->assertTrue($this->getJsGlobal($this->otherSite, 'visitorProfileAvailable'));

        // and the enabled global agrees with the API
        $this->assertFalse(API::getInstance()->isVisitorProfileEnabled($this->policySite));
    }

    /**
     * @dataProvider getSitesAndTheConsentedVisitsNoticeTheyShow
     */
    public function testTheConsentedVisitsNoticeFollowsEverySiteTheVisitsLogCovers(
        string $site,
        string $expectedNotice
    ): void {
        $this->rollUpSite = Fixture::createWebsite('2020-01-01 00:00:00');
        if ($site === 'limitedRollUp') {
            CnilPolicy::setActiveStatus($this->rollUpSite, true);
            ConsentAwareAnalytics::setEnabled(true, $this->rollUpSite);
        } elseif ($site === 'rollUpOfASiteWithoutConsentAwareAnalytics') {
            ConsentAwareAnalytics::setEnabled(false, $this->policySite);
        }
        Fixture::clearInMemoryCaches();

        $idSite = ['policy' => $this->policySite, 'other' => $this->otherSite][$site] ?? $this->rollUpSite;

        $widget = $this->dispatchLiveController('widget', ['idSite' => $idSite]);
        $this->assertSame(1, preg_match('/consented-visits-only="([^"]*)"/', $widget, $consentedVisitsOnly));
        $this->assertSame(1, preg_match('/consented-visits-only-for-some-websites="([^"]*)"/', $widget, $forSomeWebsites));
        $widgetNotice = 'none';
        if ($consentedVisitsOnly[1] === 'true') {
            $widgetNotice = $forSomeWebsites[1] === 'true' ? 'some websites' : 'this website';
        }

        $visitsLog = $this->dispatchLiveController('getVisitorLog', ['idSite' => $idSite]);
        $profile = $this->dispatchLiveController(
            'getVisitorProfilePopup',
            ['idSite' => $idSite, 'visitorId' => $this->getVisitorId('alice')]
        );

        $this->assertSame(
            [
                'widget notice' => $expectedNotice,
                'visits log notice' => $expectedNotice,
                'visitor profile notice' => $expectedNotice,
                // only the site of the page tells which segments its visits log cannot filter by
                'userId segment unavailable' => $expectedNotice === 'this website',
            ],
            [
                'widget notice' => $widgetNotice,
                'visits log notice' => $this->getConsentedVisitsNoticeShown($visitsLog),
                'visitor profile notice' => $this->getConsentedVisitsNoticeShown($profile),
                'userId segment unavailable' => in_array('userId', $this->getUnavailableSegmentsGlobal($idSite), true),
            ]
        );
    }

    public function getSitesAndTheConsentedVisitsNoticeTheyShow(): iterable
    {
        yield 'the policy site' => ['policy', 'this website'];
        yield 'a site without policy' => ['other', 'none'];
        yield 'a site whose visits log covers the policy site' => ['rollUp', 'some websites'];
        yield 'a policy site whose visits log covers the policy site' => ['limitedRollUp', 'this website'];
        // the visits log of a policy site without consent-aware analytics lists no visit at all
        yield 'a site whose visits log covers a policy site without consent-aware analytics' => [
            'rollUpOfASiteWithoutConsentAwareAnalytics',
            'none',
        ];
    }

    public function testTheVisitorProfileStillLoadsMoreVisitsWhenOnlyACoveredSiteIsLimited(): void
    {
        $this->rollUpSite = Fixture::createWebsite('2020-01-01 00:00:00');
        for ($i = 0; $i <= VisitorProfile::VISITOR_PROFILE_MAX_VISITS_TO_SHOW; $i++) {
            $this->trackVisit($this->otherSite, 'dave', self::SAFARI, 1);
        }

        $profile = $this->dispatchLiveController(
            'getVisitorProfilePopup',
            ['idSite' => $this->rollUpSite, 'visitorId' => $this->getVisitorId('dave')]
        );

        $this->assertSame('some websites', $this->getConsentedVisitsNoticeShown($profile));
        $this->assertStringContainsString('<a href="#">' . Piwik::translate('Live_LoadMoreVisits') . '</a>', $profile);
    }

    private function getConsentedVisitsNoticeShown(string $html): string
    {
        $notices = [];
        foreach (['this website' => 'Live_OnlyConsentedVisitsShown', 'some websites' => 'Live_OnlyConsentedVisitsShownForSomeWebsites'] as $notice => $key) {
            if (str_contains($html, 'severity="info">' . Piwik::translate($key) . '</div>')) {
                $notices[] = $notice;
            }
        }

        return implode(' and ', $notices) ?: 'none';
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function dispatchLiveController(string $action, array $parameters): string
    {
        $get = $_GET;
        $_GET = array_merge(['module' => 'Live', 'action' => $action, 'period' => 'day', 'date' => '2024-03-01'], $parameters);

        $outputBufferLevel = ob_get_level();
        try {
            $html = FrontController::getInstance()->fetchDispatch('Live', $action);
        } finally {
            while (ob_get_level() > $outputBufferLevel) {
                ob_end_clean();
            }
            $_GET = $get;
        }

        return html_entity_decode((string) $html, ENT_QUOTES);
    }

    /**
     * @return string[]
     */
    private function getUnavailableSegmentsGlobal(int $idSite): array
    {
        return $this->getJsGlobal($idSite, 'visitorLogUnavailableSegments');
    }

    /**
     * @return mixed
     */
    private function getJsGlobal(int $idSite, string $name)
    {
        $get = $_GET;
        $_GET['idSite'] = $idSite;

        try {
            $out = '';
            (new Live())->addJsGlobalVariables($out);
        } finally {
            $_GET = $get;
        }

        $this->assertSame(1, preg_match('/piwik\.' . preg_quote($name, '/') . ' = (.*);/', $out, $matches));

        return json_decode($matches[1], true);
    }

    public function testVisitorEcommerceTotalsOnlyCountTheConsentedVisitsOnThePolicySite(): void
    {
        $idSite = $this->createEcommercePolicySite();

        // dave orders in a visit without consent, then in a consented one
        CnilPolicy::setActiveStatus($idSite, false);
        $this->trackVisitWithOrder($idSite, 'dave', 'order-refused', 100, 0);
        $this->trackVisitWithOrder($idSite, 'dave', 'order-consented', 10, 1);
        CnilPolicy::setActiveStatus($idSite, true);
        Fixture::clearInMemoryCaches();

        $profile = API::getInstance()->getVisitorProfile($idSite, $this->getVisitorId('dave'));
        $visit = $profile['lastVisits']->getFirstRow();

        $this->assertSame(1, $profile['totalVisits']);
        $this->assertEquals(10, $visit->getColumn('totalEcommerceRevenue'));
        $this->assertEquals(1, $visit->getColumn('totalEcommerceConversions'));

        // without the policy, every order of the visitor counts
        CnilPolicy::setActiveStatus($idSite, false);
        Fixture::clearInMemoryCaches();

        $profile = API::getInstance()->getVisitorProfile($idSite, $this->getVisitorId('dave'));
        $this->assertEquals(110, $profile['lastVisits']->getFirstRow()->getColumn('totalEcommerceRevenue'));
    }

    public function testCheckingWhetherASegmentMatchesAnyVisitAlsoCountsTheVisitsWithoutConsent(): void
    {
        // the only visit of the day has no consent, as when the "processed later" notice checks a segment
        $this->trackRecentVisit($this->policySite, self::SAFARI, 0);
        $date = Date::now()->subPeriod(5, 'minute')->toString();

        $model = new Model();
        $this->assertSame([], $model->queryLogVisits([$this->policySite], 'day', $date, false, 0, 1, false, false, 'ASC'));
        $this->assertCount(1, $model->withoutConsentFilter()->queryLogVisits([$this->policySite], 'day', $date, false, 0, 1, false, false, 'ASC'));

        // and the copy leaves the model it came from filtered
        $this->assertSame([], $model->queryLogVisits([$this->policySite], 'day', $date, false, 0, 1, false, false, 'ASC'));
    }

    public function testTheRealTimeMapAndTheEcommerceLogAreOfferedOnThePolicySite(): void
    {
        $idSite = $this->createEcommercePolicySite();

        $this->assertTrue($this->isWidgetEnabled(GetRealtimeMap::class, $idSite));
        $this->assertTrue($this->isWidgetEnabled(GetEcommerceLog::class, $idSite));

        // but not once the site's own setting disables the visits log
        $settings = new MeasurableSettings($idSite);
        $settings->disableVisitorLog->setValue(true);
        $settings->save();
        Fixture::clearInMemoryCaches();

        $this->assertFalse($this->isWidgetEnabled(GetRealtimeMap::class, $idSite));
        $this->assertFalse($this->isWidgetEnabled(GetEcommerceLog::class, $idSite));
    }

    /**
     * @param class-string<\Piwik\Widget\Widget> $widgetClass
     */
    private function isWidgetEnabled(string $widgetClass, int $idSite): bool
    {
        $get = $_GET;
        $_GET['idSite'] = $idSite;

        try {
            $config = new WidgetConfig();
            $widgetClass::configure($config);
        } finally {
            $_GET = $get;
        }

        return $config->isEnabled();
    }

    private function createEcommercePolicySite(): int
    {
        $idSite = Fixture::createWebsite('2020-01-01 00:00:00', $ecommerce = 1);
        CnilPolicy::setActiveStatus($idSite, true);
        ConsentAwareAnalytics::setEnabled(true, $idSite);
        Fixture::clearInMemoryCaches();

        return $idSite;
    }

    private function trackVisitWithOrder(int $idSite, string $userId, string $orderId, float $revenue, int $consent): void
    {
        $this->time = $this->time->addHour(1);

        $tracker = Fixture::getTracker($idSite, $this->time->getDatetime(), true, true);
        $tracker->setTokenAuth(Fixture::getTokenAuth());
        $tracker->setUserAgent(self::FIREFOX);
        $tracker->setUserId($userId);
        $tracker->setForceNewVisit();
        Fixture::checkResponse($tracker->doTrackPageView('page'));

        $tracker->setForceVisitDateTime($this->time->addPeriod(1, 'minute')->getDatetime());
        Fixture::checkResponse($tracker->doTrackEcommerceOrder($orderId, $revenue));

        Db::query(
            'UPDATE ' . Common::prefixTable('log_visit') . ' SET consent = ? WHERE idvisit = ?',
            [$consent, (int) Db::fetchOne('SELECT MAX(idvisit) FROM ' . Common::prefixTable('log_visit'))]
        );
    }

    public function testThePolicyDoesNotLimitTheVisitsLogWhileItsEnforcementIsBypassed(): void
    {
        $this->assertFalse(PolicyEnforcementBypass::run(function () {
            return Live::isVisitorLogLimitedToConsentedVisits($this->policySite);
        }));
    }

    public function testTheModelOnlyKeepsTheConsentedVisitsOfThePolicySiteWhenQueryingSeveralSites(): void
    {
        $visits = (new Model())->queryLogVisits(
            [$this->policySite, $this->otherSite],
            'day',
            '2024-03-01',
            false,
            0,
            100,
            false,
            false,
            'DESC'
        );

        $idVisits = array_map('intval', array_column($visits, 'idvisit'));
        sort($idVisits);

        $this->assertSame($this->getVisitIds([
            'policy:alice:1', 'policy:bob:1',
            'other:alice:none', 'other:alice:0', 'other:alice:1',
            'other:bob:none', 'other:bob:0', 'other:bob:1',
            'other:carol:none', 'other:carol:0',
        ]), $idVisits);
    }

    public function testTheEcommerceLogOnlyListsConsentedVisitsOnThePolicySite(): void
    {
        Db::query(
            'UPDATE ' . Common::prefixTable('log_visit') . ' SET visit_goal_buyer = ? WHERE idvisit IN (?, ?, ?)',
            [VisitGoalBuyer::TYPE_BUYER_ORDERED, $this->visits['policy:alice:none'], $this->visits['policy:alice:0'], $this->visits['policy:alice:1']]
        );

        // the segment the Ecommerce log adds to list the visits with ecommerce activity
        $this->assertSame(
            $this->getVisitIds(['policy:alice:1']),
            $this->getLastVisitIds($this->policySite, 'visitEcommerceStatus!=none')
        );
    }

    public function testGetVisitorProfileWithoutVisitorIdShowsTheMostRecentConsentedVisitor(): void
    {
        $profile = API::getInstance()->getVisitorProfile($this->policySite);

        $this->assertSame([$this->visits['policy:bob:1']], $profile['lastVisits']->getColumn('idVisit'));
    }

    public function testTheSystemVisitsLogSettingStillDisablesTheVisitsLogOfThePolicySite(): void
    {
        $settings = new SystemSettings();
        $settings->disableVisitorLog->setValue(true);
        $settings->save();
        Fixture::clearInMemoryCaches();

        $this->assertFalse(Live::isVisitorLogLimitedToConsentedVisits($this->policySite));

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Visits log is deactivated globally');

        API::getInstance()->getLastVisitsDetails($this->policySite, 'day', '2024-03-01');
    }

    public function testTheSystemVisitorProfileSettingStillDisablesTheVisitorProfileOfThePolicySite(): void
    {
        $settings = new SystemSettings();
        $settings->disableVisitorProfile->setValue(true);
        $settings->save();
        Fixture::clearInMemoryCaches();

        // the visits log still lists the consented visits
        $this->assertSame($this->getVisitIds(['policy:alice:1', 'policy:bob:1']), $this->getLastVisitIds($this->policySite));

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Visitor profile is deactivated globally');

        API::getInstance()->getVisitorProfile($this->policySite, $this->getVisitorId('alice'));
    }

    public function testTheRealTimeCountersStillCountEveryVisitOfThePolicySite(): void
    {
        $this->trackRecentVisit($this->policySite, self::FIREFOX, 1);
        $this->trackRecentVisit($this->policySite, self::SAFARI, 0);
        $this->trackRecentVisit($this->policySite, self::SAFARI, null);

        // the counters behind Live.getCounters, which the policy then rounds, include the visits without consent
        $model = new Model();
        $this->assertSame(3, (int) $model->getNumVisits($this->policySite, 30, false));
        $this->assertSame(3, (int) $model->getNumActions($this->policySite, 30, false));

        // while the real-time list only holds the consented one
        // a range, so a visit tracked just before midnight is still found
        $this->assertSame(1, API::getInstance()->getLastVisitsDetails($this->policySite, 'range', 'last2')->getRowsCount());
    }

    public function testSegmentValuesAreOnlySuggestedFromConsentedVisitsOnThePolicySite(): void
    {
        $this->trackRecentVisit($this->policySite, self::FIREFOX, 1);
        $this->trackRecentVisit($this->policySite, self::SAFARI, 0);
        $this->trackRecentVisit($this->otherSite, self::FIREFOX, 1);
        $this->trackRecentVisit($this->otherSite, self::SAFARI, 0);

        $this->assertSame(['FF'], $this->getSuggestedBrowserCodes($this->policySite));
        $this->assertSame(['FF', 'SF'], $this->getSuggestedBrowserCodes($this->otherSite));
    }

    /**
     * @return string[]
     */
    private function getSuggestedBrowserCodes(int $idSite): array
    {
        $values = Request::processRequest('API.getSuggestedValuesForSegment', [
            'segmentName' => 'browserCode',
            'idSite' => $idSite,
        ]);
        sort($values);

        return $values;
    }

    private function trackRecentVisit(int $idSite, string $userAgent, ?int $consent): void
    {
        $tracker = Fixture::getTracker($idSite, Date::now()->subPeriod(5, 'minute')->getDatetime(), true, true);
        $tracker->setTokenAuth(Fixture::getTokenAuth());
        $tracker->setUserAgent($userAgent);
        $tracker->setNewVisitorId();
        $tracker->setForceNewVisit();
        Fixture::checkResponse($tracker->doTrackPageView('recent page'));

        Db::query(
            'UPDATE ' . Common::prefixTable('log_visit') . ' SET consent = ? WHERE idvisit = ?',
            [$consent, (int) Db::fetchOne('SELECT MAX(idvisit) FROM ' . Common::prefixTable('log_visit'))]
        );
    }

    /**
     * @return int[]
     */
    private function getLastVisitIds(int|string $idSite, string $segment = ''): array
    {
        $visits = API::getInstance()->getLastVisitsDetails($idSite, 'day', '2024-03-01', $segment ?: false, 100);
        $this->assertInstanceOf(DataTable::class, $visits);
        $visits->applyQueuedFilters();

        $idVisits = array_map('intval', $visits->getColumn('idVisit'));
        sort($idVisits);

        return $idVisits;
    }

    /**
     * @param string[] $keys
     * @return int[]
     */
    private function getVisitIds(array $keys): array
    {
        $idVisits = array_map(function (string $key): int {
            return $this->visits[$key];
        }, $keys);
        sort($idVisits);

        return $idVisits;
    }

    private function getVisitorId(string $userId): string
    {
        return substr(sha1($userId), 0, 16);
    }

    private function trackVisit(int $idSite, string $userId, string $userAgent, ?int $consent): int
    {
        $this->time = $this->time->addHour(1);

        $tracker = Fixture::getTracker($idSite, $this->time->getDatetime(), true, true);
        $tracker->setTokenAuth(Fixture::getTokenAuth());
        $tracker->setUserAgent($userAgent);
        $tracker->setUserId($userId);
        $tracker->setForceNewVisit();
        Fixture::checkResponse($tracker->doTrackPageView('page'));

        $idVisit = (int) Db::fetchOne('SELECT MAX(idvisit) FROM ' . Common::prefixTable('log_visit'));

        // the consent is written directly, as tracking only records it on a site measuring consent-aware analytics
        Db::query(
            'UPDATE ' . Common::prefixTable('log_visit') . ' SET consent = ? WHERE idvisit = ?',
            [$consent, $idVisit]
        );

        return $idVisit;
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
            'observers.global' => DI::add([
                ['Live.API.getIdSitesString', DI::value(function (&$idSites) {
                    if ($this->rollUpSite > 0 && array_map('intval', $idSites) === [$this->rollUpSite]) {
                        $idSites = [$this->otherSite, $this->policySite];
                    }
                })],
            ]),
        ];
    }
}
