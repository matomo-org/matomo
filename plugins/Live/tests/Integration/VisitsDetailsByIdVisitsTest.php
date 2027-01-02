<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Live\tests\Integration;

use Piwik\Common;
use Piwik\Date;
use Piwik\Db;
use Piwik\NoAccessException;
use Piwik\Piwik;
use Piwik\Plugins\Live\API;
use Piwik\Plugins\Live\MeasurableSettings;
use Piwik\Plugins\Live\Model;
use Piwik\Plugins\PrivacyManager\Settings\ConsentAwareAnalytics;
use Piwik\Policy\CnilPolicy;
use Piwik\Policy\PolicyEnforcementBypass;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * Plugins load given visits of a website through API::getVisitsDetailsByIdVisits(), which never returns a visit
 * the visits log of that website may not list.
 *
 * @group Live
 * @group VisitsDetailsByIdVisitsTest
 * @group Plugins
 */
class VisitsDetailsByIdVisitsTest extends IntegrationTestCase
{
    /**
     * Site under the CNIL policy, measuring consent-aware analytics.
     */
    private int $policySite;

    /**
     * Site without any policy.
     */
    private int $otherSite;

    /**
     * Visit ids keyed by "<site>:<consent>".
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

        $this->policySite = Fixture::createWebsite('2020-01-01 00:00:00');
        $this->otherSite = Fixture::createWebsite('2020-01-01 00:00:00');
        $this->time = Date::factory('2024-03-01 00:00:00');

        foreach (['policy' => $this->policySite, 'other' => $this->otherSite] as $siteKey => $idSite) {
            foreach (['none' => null, '1' => 1] as $consentKey => $consent) {
                $this->visits["$siteKey:$consentKey"] = $this->trackVisit($idSite, $consent);
            }
        }

        CnilPolicy::setActiveStatus($this->policySite, true);
        ConsentAwareAnalytics::setEnabled(true, $this->policySite);
        Fixture::clearInMemoryCaches();
    }

    public function tearDown(): void
    {
        FakeAccess::$superUser = true;
        CnilPolicy::setActiveStatus($this->policySite, false);

        parent::tearDown();
    }

    public function testOnlyTheConsentedVisitIsReturnedOnThePolicySite(): void
    {
        $this->assertSame(
            [$this->visits['policy:1']],
            $this->getIdVisits($this->policySite, [$this->visits['policy:none'], $this->visits['policy:1']])
        );
    }

    public function testTheConsentedVisitsOnlyConditionIsKeptOnAModelWithoutConsentFilter(): void
    {
        $rows = (new Model())->withoutConsentFilter()->queryLogVisitsByIdVisits(
            $this->policySite,
            [$this->visits['policy:none'], $this->visits['policy:1']]
        );

        $this->assertSame([$this->visits['policy:1']], array_map('intval', array_column($rows, 'idvisit')));
    }

    public function testEveryVisitOfThePolicySiteIsReturnedWhileThePolicyEnforcementIsBypassed(): void
    {
        $idVisits = PolicyEnforcementBypass::run(function (): array {
            return $this->getIdVisits($this->policySite, [$this->visits['policy:none'], $this->visits['policy:1']]);
        });

        $this->assertSame([$this->visits['policy:1'], $this->visits['policy:none']], $idVisits);
    }

    public function testASiteAddedByAListenerWhoseVisitsLogIsDisabledIsLeftOut(): void
    {
        $settings = new MeasurableSettings($this->otherSite);
        $settings->disableVisitorLog->setValue(true);
        $settings->save();
        Fixture::clearInMemoryCaches();

        $this->replaceSitesOfTheVisitsLog([$this->otherSite]);

        $this->assertSame([], $this->getIdVisits($this->policySite, [$this->visits['other:none'], $this->visits['other:1']]));
    }

    public function testOnlyTheConsentedVisitsOfThePolicySiteAreReturnedWhenAListenerAddsAnotherSite(): void
    {
        $this->replaceSitesOfTheVisitsLog([$this->policySite, $this->otherSite]);

        $this->assertSame(
            [$this->visits['other:1'], $this->visits['other:none'], $this->visits['policy:1']],
            $this->getIdVisits($this->otherSite, array_values($this->visits))
        );
    }

    public function testEveryVisitIsReturnedOnASiteWithoutPolicy(): void
    {
        // most recent first, as in the visits log
        $this->assertSame(
            [$this->visits['other:1'], $this->visits['other:none']],
            $this->getIdVisits($this->otherSite, [$this->visits['other:none'], (string) $this->visits['other:1'], $this->visits['other:none']])
        );
    }

    public function testAVisitOfAnotherSiteOrAnUnknownVisitIsLeftOutLikeANonConsentedOne(): void
    {
        $this->assertSame(
            [],
            $this->getIdVisits($this->policySite, [$this->visits['other:1'], 999999, $this->visits['policy:none']])
        );
        $this->assertSame([], $this->getIdVisits($this->otherSite, [$this->visits['policy:1'], 999999]));
        $this->assertSame([], $this->getIdVisits($this->otherSite, []));
    }

    public function testFiveHundredVisitIdsAreAcceptedOnceDuplicatesAreRemoved(): void
    {
        $idVisits = range($this->visits['other:1'], $this->visits['other:1'] + 499);
        $idVisits[] = $this->visits['other:1'];

        $this->assertSame([$this->visits['other:1']], $this->getIdVisits($this->otherSite, $idVisits));
    }

    public function testTheVisitIsEnrichedAsInTheVisitsLog(): void
    {
        $visits = API::getInstance()->getVisitsDetailsByIdVisits($this->policySite, [$this->visits['policy:1']]);
        $visit = $visits->getFirstRow()->getColumns();

        $this->assertSame($this->policySite, (int) $visit['idSite']);
        $this->assertSame('consented', $visit['consentState']);
        $this->assertCount(1, $visit['actionDetails']);
        $this->assertSame('action', $visit['actionDetails'][0]['type']);
        $this->assertSame('page', $visit['actionDetails'][0]['pageTitle']);
    }

    public function testTheActionsAreOnlyFetchedWhenAsked(): void
    {
        $api = API::getInstance();
        $idVisits = [$this->visits['policy:1']];

        $withActions = $api->getVisitsDetailsByIdVisits($this->policySite, $idVisits, false)->getFirstRow();
        $withoutActions = $api->getVisitsDetailsByIdVisits($this->policySite, $idVisits, true)->getFirstRow();

        $this->assertCount(1, $withActions->getColumn('actionDetails'));
        $this->assertSame([], $withoutActions->getColumn('actionDetails'));
        $this->assertSame($this->visits['policy:1'], (int) $withoutActions->getColumn('idVisit'));
    }

    public function testViewAccessToTheSiteIsRequired(): void
    {
        FakeAccess::$superUser = false;
        FakeAccess::$idSitesView = [$this->otherSite];

        $this->expectException(NoAccessException::class);

        API::getInstance()->getVisitsDetailsByIdVisits($this->policySite, [$this->visits['policy:1']]);
    }

    public function testThePolicySiteWithoutConsentAwareAnalyticsIsRejected(): void
    {
        ConsentAwareAnalytics::setEnabled(false, $this->policySite);
        Fixture::clearInMemoryCaches();

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Visits log is deactivated');

        API::getInstance()->getVisitsDetailsByIdVisits($this->policySite, [$this->visits['policy:1']]);
    }

    public function testAWebsiteIdThatIsNotPositiveIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The website id must be a positive integer.');

        API::getInstance()->getVisitsDetailsByIdVisits(0, [$this->visits['other:1']]);
    }

    /**
     * @dataProvider getInvalidIdVisits
     *
     * @param mixed[] $idVisits
     */
    public function testInvalidVisitIdsAreRejected(array $idVisits, string $expectedMessage): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        API::getInstance()->getVisitsDetailsByIdVisits($this->otherSite, $idVisits);
    }

    /**
     * @return iterable<string, array{0: mixed[], 1: string}>
     */
    public function getInvalidIdVisits(): iterable
    {
        yield 'zero' => [[0], 'positive integer'];
        yield 'negative' => [[-1], 'positive integer'];
        yield 'not a number' => [['3abc'], 'positive integer'];
        yield 'float' => [[1.5], 'positive integer'];
        yield 'whole float' => [[1.0], 'positive integer'];
        yield 'boolean' => [[true], 'positive integer'];
        yield 'null' => [[null], 'positive integer'];
        yield 'zero string' => [['0'], 'positive integer'];
        yield 'leading zero' => [['05'], 'positive integer'];
        yield 'surrounding spaces' => [[' 5 '], 'positive integer'];
        yield 'plus sign' => [['+5'], 'positive integer'];
        yield 'beyond the largest integer' => [['99999999999999999999'], 'positive integer'];
        yield 'too many' => [range(1, 501), 'At most 500 visits'];
    }

    /**
     * @param array<int|string> $idVisits
     * @return int[]
     */
    private function getIdVisits(int $idSite, array $idVisits): array
    {
        $visits = API::getInstance()->getVisitsDetailsByIdVisits($idSite, $idVisits);

        return array_map('intval', $visits->getColumn('idVisit'));
    }

    /**
     * @param int[] $idSites
     */
    private function replaceSitesOfTheVisitsLog(array $idSites): void
    {
        Piwik::addAction('Live.API.getIdSitesString', function (&$sites) use ($idSites) {
            $sites = $idSites;
        });
    }

    private function trackVisit(int $idSite, ?int $consent): int
    {
        $this->time = $this->time->addHour(1);

        $tracker = Fixture::getTracker($idSite, $this->time->getDatetime(), true, true);
        $tracker->setTokenAuth(Fixture::getTokenAuth());
        $tracker->setNewVisitorId();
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
        ];
    }
}
