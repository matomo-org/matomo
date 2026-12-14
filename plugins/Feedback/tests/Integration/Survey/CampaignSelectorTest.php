<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Integration\Survey;

use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Piwik;
use Piwik\Plugin;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Plugins\Feedback\Survey\CampaignSelector;
use Piwik\Plugins\Feedback\Survey\CampaignStore;
use Piwik\Plugins\Feedback\Survey\MetricResults;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * Selects campaigns with Matomo's own access, plugin manager and storage, as a page load would.
 *
 * @group Feedback
 * @group Survey
 */
class CampaignSelectorTest extends IntegrationTestCase
{
    private CampaignStore $store;

    private int $outboundRequests = 0;

    /**
     * @var array<string, mixed>
     */
    private array $originalGeneral;

    public function setUp(): void
    {
        parent::setUp();

        Fixture::createWebsite('2026-01-01 00:00:00');
        Fixture::createWebsite('2026-01-01 00:00:00');

        $this->originalGeneral = Config::getInstance()->General;
        $general = $this->originalGeneral;
        $general['enable_internet_features'] = 1;
        Config::getInstance()->General = $general;

        Piwik::addAction('Http.sendHttpRequest', function () {
            $this->outboundRequests++;
        });

        $this->store = StaticContainer::get(CampaignStore::class);
        $this->store->save([
            'campaigns' => [
                $this->campaign('everyone', '2099-06-30', []),
                $this->campaign('view-users', '2099-06-30', ['userTypes' => ['view']]),
                $this->campaign('admins', '2099-01-31', ['userTypes' => ['admin']]),
                $this->campaign('superusers', '2099-12-31', ['userTypes' => ['superuser']]),
                $this->campaign('on-premise-without-premium', '2099-12-31', [
                    'instanceTypes' => ['onpremise'],
                    'plugins' => ['active' => ['Feedback'], 'inactive' => [], 'noPremiumPlugins' => true],
                ]),
                $this->campaign('cloud', '2099-12-31', ['instanceTypes' => ['cloud']]),
                $this->campaign('large-installations', '2099-12-31', [
                    'metrics' => [['metric' => 'nb_visits', 'period' => 'month', 'date' => 'previous3', 'min' => 1]],
                ]),
            ],
            'invitationIntervalMonths' => 12,
        ]);
    }

    public function tearDown(): void
    {
        Config::getInstance()->General = $this->originalGeneral;

        parent::tearDown();
    }

    public function testAnonymousUsersGetNoCampaign(): void
    {
        FakeAccess::clearAccess(false, [], [1], 'anonymous');

        $this->assertSelected([], 1);
    }

    public function testAViewUserGetsTheCampaignsForTheirRoleOnTheSite(): void
    {
        FakeAccess::clearAccess(false, [], [1], 'viewer');

        $this->assertSelected(['everyone', 'view-users', 'on-premise-without-premium'], 1);
        $this->assertSelected(['everyone', 'on-premise-without-premium'], 2);
        $this->assertSelected(['everyone', 'on-premise-without-premium'], null);
    }

    public function testAWriteUserGetsNoRoleCampaign(): void
    {
        FakeAccess::clearAccess(false, [], [], 'writer', [1]);

        $this->assertSelected(['everyone', 'on-premise-without-premium'], 1);
    }

    public function testAnAdminGetsTheAdminCampaign(): void
    {
        FakeAccess::clearAccess(false, [1], [], 'admin');

        $this->assertSelected(['admins', 'everyone', 'on-premise-without-premium'], 1);
    }

    public function testASuperuserGetsTheSuperuserCampaignOnAnySiteOrNone(): void
    {
        FakeAccess::clearAccess(true);

        $this->assertSelected(['everyone', 'on-premise-without-premium', 'superusers'], 1);
        $this->assertSelected(['everyone', 'on-premise-without-premium', 'superusers'], null);
    }

    public function testAMetricCampaignNeedsAStoredResult(): void
    {
        FakeAccess::clearAccess(true);
        StaticContainer::get(MetricResults::class)->save(['large-installations' => true], $this->store->getRefreshedAt());

        $this->assertContains('large-installations', $this->getSelectedIds(1));

        StaticContainer::get(MetricResults::class)->save(['large-installations' => false], $this->store->getRefreshedAt());

        $this->assertNotContains('large-installations', $this->getSelectedIds(1));
    }

    public function testActivatingAPremiumPluginChangesTheSelectionOnTheNextLoad(): void
    {
        FakeAccess::clearAccess(true);
        $this->assertContains('on-premise-without-premium', $this->getSelectedIds(1));

        $manager = PluginManager::getInstance();
        $premium = new Plugin('Feedback');
        $information = new \ReflectionProperty(Plugin::class, 'pluginInformation');
        $information->setValue($premium, ['name' => 'ExamplePremium', 'price' => ['base' => 99]]);
        $manager->addLoadedPlugin('ExamplePremium', $premium);
        $manager->loadPlugins(array_merge($manager->getActivatedPlugins(), ['ExamplePremium']));

        try {
            $this->assertTrue($manager->hasPremiumFeatures());
            $this->assertNotContains('on-premise-without-premium', $this->getSelectedIds(1));

            $manager->loadPlugins(array_diff($manager->getActivatedPlugins(), ['ExamplePremium']));

            $this->assertFalse($manager->hasPremiumFeatures());
            $this->assertContains('on-premise-without-premium', $this->getSelectedIds(1));
        } finally {
            $manager->unloadPlugin($premium);
            $manager->loadPlugins(array_diff($manager->getActivatedPlugins(), ['ExamplePremium']));
        }
    }

    public function testCampaignsAreSelectedWithoutRequestsOrArchiving(): void
    {
        FakeAccess::clearAccess(true);

        $this->getSelectedIds(1);

        $this->assertSame(0, $this->outboundRequests);
    }

    public function testAnExpiredCampaignIsNotSelected(): void
    {
        FakeAccess::clearAccess(true);
        Date::$now = Date::factory('2099-02-01')->getTimestamp();
        $this->store->save(['campaigns' => [
            $this->campaign('admins', '2099-01-31', []),
            $this->campaign('everyone', '2099-06-30', []),
        ], 'invitationIntervalMonths' => 12]);

        try {
            $this->assertSelected(['everyone'], 1);
        } finally {
            Date::$now = null;
        }
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
        ];
    }

    /**
     * @param string[] $expected
     */
    private function assertSelected(array $expected, ?int $idSite): void
    {
        $this->assertSame($expected, $this->getSelectedIds($idSite));
    }

    /**
     * @return string[]
     */
    private function getSelectedIds(?int $idSite): array
    {
        // a new instance, as each page load gets one
        $selector = StaticContainer::getContainer()->make(CampaignSelector::class);

        return array_column($selector->getEligibleCampaigns($idSite), 'id');
    }

    /**
     * @param array<string, mixed> $targeting
     * @return array<string, mixed>
     */
    private function campaign(string $id, string $endDate, array $targeting): array
    {
        return array_merge([
            'id' => $id,
            'enabled' => true,
            'endDate' => $endDate,
            'surveyUrl' => 'https://example-survey-tool.com/s/' . $id,
            'percentage' => 100,
        ], $targeting);
    }
}
