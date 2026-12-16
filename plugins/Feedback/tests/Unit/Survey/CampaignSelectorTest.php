<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Unit\Survey;

use PHPUnit\Framework\TestCase;
use Piwik\Date;
use Piwik\Plugins\Feedback\Survey\CampaignParser;
use Piwik\Plugins\Feedback\Survey\CampaignStore;
use Piwik\Plugins\Feedback\Survey\Cohort;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\InMemoryCampaignStore;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\InMemoryMetricResults;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\TestCampaignSelector;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\TestCohort;

/**
 * @group Feedback
 * @group Survey
 */
class CampaignSelectorTest extends TestCase
{
    // 2027-03-31 12:00:00 UTC
    private const NOW = 1806494400;

    private const ID_SITE = 3;

    private InMemoryCampaignStore $store;
    private InMemoryMetricResults $metricResults;
    private TestCohort $cohort;
    private TestCampaignSelector $selector;

    public function setUp(): void
    {
        parent::setUp();

        Date::$now = self::NOW;
        $this->store = new InMemoryCampaignStore(new CampaignParser());
        $this->metricResults = new InMemoryMetricResults($this->store);
        $this->cohort = new TestCohort();
        $this->selector = new TestCampaignSelector($this->store, $this->metricResults, $this->cohort);
        $this->selector->roles = [self::ID_SITE => 'admin'];
    }

    public function tearDown(): void
    {
        Date::$now = null;

        parent::tearDown();
    }

    public function testAnEmptyStoreSelectsNothing(): void
    {
        $this->assertSame([], $this->selector->getEligibleCampaigns(self::ID_SITE));
    }

    public function testAnInvalidStoreSelectsNothing(): void
    {
        $this->store->option = '{"campaigns": "none"}';

        $this->assertSame([], $this->selector->getEligibleCampaigns(self::ID_SITE));
    }

    public function testACampaignWithoutTargetingIsSelected(): void
    {
        $this->storeCampaigns([$this->campaign('a')]);

        $this->assertSelected(['a'], self::ID_SITE);
    }

    public function testAnonymousUsersAreNeverSelected(): void
    {
        $this->storeCampaigns([$this->campaign('a')]);
        $this->selector->anonymous = true;

        $this->assertSelected([], self::ID_SITE);
        $this->assertSelected([], null);
    }

    public function testNothingIsSelectedWithWhiteLabel(): void
    {
        $this->storeCampaigns([$this->campaign('a')]);
        $this->selector->superUser = true;
        $this->selector->activatedPlugins = ['WhiteLabel'];

        $this->assertSelected([], self::ID_SITE);
    }

    public function testACampaignIsLeftOutOnceItsEndDateHasPassed(): void
    {
        $this->storeCampaigns([$this->campaign('a', ['endDate' => '2027-04-01'])]);

        $this->assertSelected(['a'], self::ID_SITE);

        // 2027-04-01 23:59:59 UTC: still served on its end date
        Date::$now = 1806623999;
        $this->assertSelected(['a'], self::ID_SITE);

        // no refresh needed
        Date::$now = 1806624000;
        $this->assertSelected([], self::ID_SITE);
    }

    public function testAnExpiredCampaignIsLeftOutEvenWhenTheStoreReturnsIt(): void
    {
        $store = new class (new CampaignParser()) extends CampaignStore {
            public function getCampaigns(): array
            {
                return [
                    ['id' => 'expired', 'endDate' => '2027-03-30', 'percentage' => 100, 'enabled' => true, 'surveyUrl' => 'https://example.com'],
                    ['id' => 'current', 'endDate' => '2027-03-31', 'percentage' => 100, 'enabled' => true, 'surveyUrl' => 'https://example.com'],
                ];
            }
        };

        $selector = new TestCampaignSelector($store, $this->metricResults, $this->cohort);
        $selector->roles = [self::ID_SITE => 'view'];

        $this->assertSame(['current'], array_column($selector->getEligibleCampaigns(self::ID_SITE), 'id'));
    }

    /**
     * @dataProvider getUserTypeCases
     * @param string[] $userTypes
     */
    public function testUserTypesMatchTheRoleOnTheSelectedSite(array $userTypes, string $role, bool $superUser, bool $expected): void
    {
        $this->storeCampaigns([$this->campaign('a', ['userTypes' => $userTypes])]);
        $this->selector->roles = [self::ID_SITE => $role];
        $this->selector->superUser = $superUser;

        $this->assertSelected($expected ? ['a'] : [], self::ID_SITE);
    }

    public function getUserTypeCases(): iterable
    {
        yield 'view matches view' => [['view'], 'view', false, true];
        yield 'view does not match write' => [['view'], 'write', false, false];
        yield 'view does not match admin' => [['view'], 'admin', false, false];
        yield 'write matches write' => [['write'], 'write', false, true];
        yield 'write does not match view' => [['write'], 'view', false, false];
        yield 'admin matches admin' => [['admin'], 'admin', false, true];
        yield 'admin does not match write' => [['admin'], 'write', false, false];
        yield 'several types' => [['view', 'admin'], 'admin', false, true];
        yield 'no access matches nothing' => [['view', 'write', 'admin'], 'noaccess', false, false];
        yield 'capitalised types' => [['View', 'Admin'], 'admin', false, true];
        yield 'superuser matches a superuser' => [['superuser'], 'admin', true, true];
        yield 'admin alone does not match a superuser' => [['admin'], 'admin', true, false];
        yield 'all roles but superuser do not match a superuser' => [['view', 'write', 'admin'], 'admin', true, false];
        yield 'superuser does not match an admin' => [['superuser'], 'admin', false, false];
        yield 'unknown type matches nobody' => [['owner'], 'admin', false, false];
    }

    public function testRolesDoNotMatchWithoutASelectedSite(): void
    {
        $this->storeCampaigns([$this->campaign('a', ['userTypes' => ['view', 'write', 'admin']])]);

        $this->assertSelected([], null);
    }

    public function testRolesAreMatchedOnTheGivenSite(): void
    {
        $this->storeCampaigns([$this->campaign('a', ['userTypes' => ['admin']])]);
        $this->selector->roles = [1 => 'view', self::ID_SITE => 'admin'];

        $this->assertSelected(['a'], self::ID_SITE);
        $this->assertSelected([], 1);
        $this->assertSelected([], 2);
    }

    public function testASuperuserIsMatchedWithoutASelectedSite(): void
    {
        $this->storeCampaigns([$this->campaign('a', ['userTypes' => ['superuser']])]);
        $this->selector->superUser = true;

        $this->assertSelected(['a'], null);
    }

    /**
     * @dataProvider getInstanceTypeCases
     * @param mixed $instanceTypes
     */
    public function testInstanceTypes($instanceTypes, bool $cloud, bool $expected): void
    {
        $this->storeCampaigns([$this->campaign('a', ['instanceTypes' => $instanceTypes])]);
        $this->selector->activatedPlugins = $cloud ? ['Cloud'] : [];

        $this->assertSelected($expected ? ['a'] : [], self::ID_SITE);
    }

    public function getInstanceTypeCases(): iterable
    {
        yield 'cloud on Cloud' => [['cloud'], true, true];
        yield 'cloud on premise' => [['cloud'], false, false];
        yield 'onpremise on premise' => [['onpremise'], false, true];
        yield 'onpremise on Cloud' => [['onpremise'], true, false];
        yield 'both on Cloud' => [['onpremise', 'cloud'], true, true];
        yield 'both on premise' => [['onpremise', 'cloud'], false, true];
        yield 'empty sets no condition' => [[], false, true];
        yield 'null sets no condition' => [null, true, true];
        yield 'a string is malformed' => ['cloud', true, false];
        yield 'an object is malformed' => [['type' => 'cloud'], true, false];
        yield 'a non-string entry is malformed' => [['cloud', 1], true, false];
    }

    /**
     * @dataProvider getPluginCases
     * @param mixed $plugins
     * @param string[] $activated
     */
    public function testPlugins($plugins, array $activated, bool $premium, bool $expected): void
    {
        $this->storeCampaigns([$this->campaign('a', ['plugins' => $plugins])]);
        $this->selector->activatedPlugins = $activated;
        $this->selector->premiumPluginActivated = $premium;

        $this->assertSelected($expected ? ['a'] : [], self::ID_SITE);
    }

    public function getPluginCases(): iterable
    {
        $none = ['active' => [], 'inactive' => [], 'noPremiumPlugins' => false];

        yield 'no condition' => [$none, [], true, true];
        yield 'empty object' => [[], [], true, true];
        yield 'null' => [null, [], true, true];
        yield 'active plugin activated' => [['active' => ['Goals', 'Funnels']] + $none, ['Goals', 'Funnels'], false, true];
        yield 'active plugin not activated' => [['active' => ['Goals', 'Funnels']] + $none, ['Goals'], false, false];
        yield 'inactive plugin not activated' => [['inactive' => ['Funnels']] + $none, ['Goals'], false, true];
        yield 'inactive plugin activated' => [['inactive' => ['Funnels']] + $none, ['Funnels'], false, false];
        yield 'no premium plugins without one' => [['noPremiumPlugins' => true] + $none, ['Goals'], false, true];
        yield 'no premium plugins with one' => [['noPremiumPlugins' => true] + $none, ['Goals'], true, false];
        yield 'noPremiumPlugins false with one' => [$none, [], true, true];
        yield 'only noPremiumPlugins given' => [['noPremiumPlugins' => true], [], false, true];
        yield 'a list is malformed' => [['Goals'], ['Goals'], false, false];
        yield 'a string is malformed' => ['Goals', ['Goals'], false, false];
        yield 'active not a list' => [['active' => 'Goals'] + $none, ['Goals'], false, false];
        yield 'inactive with a non-string' => [['inactive' => [1]] + $none, [], false, false];
        yield 'noPremiumPlugins not a boolean' => [['noPremiumPlugins' => 1] + $none, [], false, false];
        yield 'an unknown key' => [['minVersion' => '6.0.0'] + $none, [], false, false];
        yield 'only an unknown key' => [['minVersion' => '6.0.0'], [], false, false];
    }

    /**
     * @dataProvider getMetricCases
     * @param mixed $metrics
     */
    public function testMetricsUseTheStoredResult($metrics, ?bool $stored, bool $expected): void
    {
        $this->selector->superUser = true;
        $this->storeCampaigns([$this->campaign('a', ['metrics' => $metrics])]);
        if (null !== $stored) {
            $this->metricResults->save(['a' => $stored], $this->store->getRefreshedAt());
        }

        $this->assertSelected($expected ? ['a'] : [], self::ID_SITE);
    }

    public function getMetricCases(): iterable
    {
        $rule = ['metric' => 'nb_visits', 'period' => 'day', 'date' => 'previous7', 'min' => 1];

        yield 'matched' => [[$rule], true, true];
        yield 'not matched' => [[$rule], false, false];
        yield 'not evaluated' => [[$rule], null, false];
        yield 'empty sets no condition' => [[], null, true];
        yield 'null sets no condition' => [null, null, true];
        yield 'malformed and not evaluated' => ['nb_visits', null, false];
    }

    public function testMetricsSelectOnlySuperusers(): void
    {
        $rule = ['metric' => 'nb_visits', 'period' => 'day', 'date' => 'previous7', 'min' => 1];
        $this->storeCampaigns([
            $this->campaign('metrics-for-everyone', ['metrics' => [$rule]]),
            $this->campaign('metrics-for-admins', ['metrics' => [$rule], 'userTypes' => ['admin', 'superuser']]),
            $this->campaign('no-metrics-for-admins', ['userTypes' => ['admin']]),
        ]);
        $this->metricResults->save(
            ['metrics-for-everyone' => true, 'metrics-for-admins' => true],
            $this->store->getRefreshedAt()
        );

        $this->assertSelected(['no-metrics-for-admins'], self::ID_SITE);

        $this->selector->superUser = true;
        $this->assertSelected(['metrics-for-admins', 'metrics-for-everyone'], self::ID_SITE);
    }

    public function testMetricResultsOfAnEarlierListAreNotUsed(): void
    {
        $this->selector->superUser = true;
        $rule = ['metric' => 'nb_visits', 'period' => 'day', 'date' => 'previous7', 'min' => 1];
        $this->storeCampaigns([$this->campaign('a', ['metrics' => [$rule]])]);
        $this->metricResults->save(['a' => true], $this->store->getRefreshedAt());

        Date::$now = self::NOW + 3600;
        $this->storeCampaigns([$this->campaign('a', ['metrics' => [$rule]])]);

        $this->assertSelected([], self::ID_SITE);
    }

    public function testMetricResultsAreReadOncePerSelection(): void
    {
        $this->selector->superUser = true;
        $rule = ['metric' => 'nb_visits', 'period' => 'day', 'date' => 'previous7', 'min' => 1];
        $this->storeCampaigns([
            $this->campaign('a', ['metrics' => [$rule]]),
            $this->campaign('b', ['metrics' => [$rule]]),
            $this->campaign('c', ['metrics' => [$rule]]),
            $this->campaign('d'),
        ]);
        $this->metricResults->save(['a' => true, 'b' => false, 'c' => true], $this->store->getRefreshedAt());

        $this->assertSelected(['a', 'c', 'd'], self::ID_SITE);
        $this->assertSame(1, $this->metricResults->loads);

        $this->metricResults->save(['a' => false, 'b' => true, 'c' => true], $this->store->getRefreshedAt());
        $this->assertSelected(['b', 'c', 'd'], self::ID_SITE);
        $this->assertSame(2, $this->metricResults->loads);
    }

    public function testCampaignsOutsideTheCohortAreLeftOut(): void
    {
        $in = $this->findCampaignIdWithBucket(true);
        $out = $this->findCampaignIdWithBucket(false);
        $this->storeCampaigns([$this->campaign($in, ['percentage' => 50]), $this->campaign($out, ['percentage' => 50])]);

        $this->assertSelected([$in], self::ID_SITE);
    }

    public function testZeroPercentIsNeverSelected(): void
    {
        $this->storeCampaigns([$this->campaign('a', ['percentage' => 0])]);

        $this->assertSelected([], self::ID_SITE);
    }

    public function testEveryConditionMustMatch(): void
    {
        $this->storeCampaigns([$this->campaign('a', [
            'userTypes' => ['admin'],
            'instanceTypes' => ['onpremise'],
            'plugins' => ['active' => ['Goals'], 'inactive' => [], 'noPremiumPlugins' => true],
        ])]);
        $this->selector->activatedPlugins = ['Goals'];

        $this->assertSelected(['a'], self::ID_SITE);

        $this->selector->premiumPluginActivated = true;
        $this->assertSelected([], self::ID_SITE);

        $this->selector->premiumPluginActivated = false;
        $this->selector->roles = [self::ID_SITE => 'write'];
        $this->assertSelected([], self::ID_SITE);
    }

    public function testCampaignsAreOrderedByEndDateThenId(): void
    {
        $this->storeCampaigns([
            $this->campaign('c', ['endDate' => '2027-06-30', 'priority' => 1]),
            $this->campaign('b', ['endDate' => '2027-12-31']),
            $this->campaign('d', ['endDate' => '2027-04-15']),
            $this->campaign('a', ['endDate' => '2027-06-30', 'priority' => 9]),
            $this->campaign('B', ['endDate' => '2027-06-30']),
        ]);

        // byte order, so upper case comes first
        $this->assertSelected(['d', 'B', 'a', 'c', 'b'], self::ID_SITE);
    }

    public function testSelectedCampaignsAreReturnedAsStored(): void
    {
        $campaign = $this->campaign('a', ['bannerText' => 'Tell us', 'userTypes' => ['admin']]);
        $this->storeCampaigns([$campaign]);

        $this->assertSame([$campaign], $this->selector->getEligibleCampaigns(self::ID_SITE));
    }

    /**
     * @param string[] $expectedIds
     */
    private function assertSelected(array $expectedIds, ?int $idSite): void
    {
        $this->assertSame($expectedIds, array_column($this->selector->getEligibleCampaigns($idSite), 'id'));
    }

    /**
     * @param list<array<string, mixed>> $campaigns
     */
    private function storeCampaigns(array $campaigns): void
    {
        $this->store->save(['campaigns' => $campaigns, 'invitationIntervalMonths' => 12]);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function campaign(string $id, array $fields = []): array
    {
        return array_merge([
            'id' => $id,
            'enabled' => true,
            'endDate' => '2027-12-31',
            'surveyUrl' => 'https://example-survey-tool.com/s/' . $id,
            'percentage' => 100,
        ], $fields);
    }

    private function findCampaignIdWithBucket(bool $inCohort): string
    {
        for ($i = 0; $i < 100; $i++) {
            if (Cohort::isInCohort($this->cohort->uniqueId, 'campaign-' . $i, 50) === $inCohort) {
                return 'campaign-' . $i;
            }
        }

        $this->fail('No campaign found');
    }
}
