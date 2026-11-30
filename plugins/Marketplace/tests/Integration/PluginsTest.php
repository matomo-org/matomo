<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Marketplace\tests\Integration;

use Matomo\Cache\Backend\ArrayCache;
use Matomo\Cache\Lazy;
use Piwik\Plugins\Marketplace\API;
use Piwik\Plugins\Marketplace\Consumer;
use Piwik\Plugins\Marketplace\Input\PurchaseType;
use Piwik\Plugins\Marketplace\Input\Sort;
use Piwik\Plugins\Marketplace\Plugins;
use Piwik\Plugins\Marketplace\tests\Framework\Mock\Client;
use Piwik\Plugins\Marketplace\tests\Framework\Mock\Service;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\ProfessionalServices\Advertising;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Plugin;
use Piwik\Version;

/**
 * @group Marketplace
 * @group PluginsTest
 * @group Plugins
 */
class PluginsTest extends IntegrationTestCase
{
    /**
     * @var Plugins
     */
    private $plugins;

    /**
     * @var Service
     */
    private $service;

    /**
     * @var Service
     */
    private $consumerService;

    /**
     * @var Client
     */
    private $marketplaceClient;

    private const TEST_UNIQUE_ID = 'test-unique-id';

    public function setUp(): void
    {
        parent::setUp();

        API::unsetInstance();

        $this->service = new Service();
        $this->consumerService = new Service();
        $this->marketplaceClient = Client::build($this->service);

        $this->plugins = new Plugins(
            $this->marketplaceClient,
            new Consumer(Client::build($this->consumerService)),
            new Advertising()
        );
    }

    public function testGetAllAvailablePluginNamesNoPluginsFound()
    {
        $pluginNames = $this->plugins->getAllAvailablePluginNames();
        $this->assertSame([], $pluginNames);
    }

    public function testGetAllAvailablePluginNames()
    {
        $this->service->returnFixture([
            'v2.0_themes.json', 'v2.0_plugins.json',
        ]);
        $pluginNames = $this->plugins->getAllAvailablePluginNames();
        $expected =  [
            'AnotherBlackTheme',
            'Barometer',
            'Counter',
            'CustomAlerts',
            'CustomOptOut',
            'FeedAnnotation',
            'IPv6Usage',
            'LiveTab',
            'LoginHttpAuth',
            'page2images-visual-link',
            'PaidPlugin1',
            'ReferrersManager',
            'SecurityInfo',
            'TasksTimetable',
            'TreemapVisualization',
        ];
        foreach ($expected as $name) {
            self::assertTrue(in_array($name, $pluginNames));
        }
    }

    public function testGetAvailablePluginNamesNoPluginsFound()
    {
        $pluginNames = $this->plugins->getAvailablePluginNames($themesOnly = true);
        $this->assertSame([], $pluginNames);

        $pluginNames = $this->plugins->getAvailablePluginNames($themesOnly = false);
        $this->assertSame([], $pluginNames);
    }

    public function testGetAvailablePluginNamesShouldReturnPluginNames()
    {
        $this->service->returnFixture('v2.0_themes.json');
        $pluginNames = $this->plugins->getAvailablePluginNames($themesOnly = true);
        $this->assertSame([
            'AnotherBlackTheme',
            'Darkness',
            'Proteus_Bold',
            'Terrano',
            'CoffeeCup',
            'Vale',
            'ModernBlue',
            'ModernGreen'], $pluginNames);

        $this->service->returnFixture('v2.0_plugins.json');
        $pluginNames = $this->plugins->getAvailablePluginNames($themesOnly = false);
        $this->assertSame($this->getExpectedPluginNames(), $pluginNames);
    }

    public function testGetAvailablePluginNamesShouldCallCorrectApi()
    {
        $this->plugins->getAvailablePluginNames($themesOnly = true);
        $this->assertSame('themes', $this->service->action);

        $this->plugins->getAvailablePluginNames($themesOnly = false);
        $this->assertSame('plugins', $this->service->action);
    }

    public function testGetLicenseValidInfoNoSuchPluginExists()
    {
        $plugin = $this->plugins->getPluginInfo('fooBarBaz');
        $this->assertSame([], $plugin);
    }

    public function testEnrichmentReplacesTheEmbeddedLicenseWithTheOneTheFlagsCameFrom()
    {
        // PaidPlugin1's own entry embeds "license": null while the consumer response holds an
        // exceeded one. Plugins\InvalidLicenses classifies the admin-page license banners off
        // consumer.license, so an enriched plugin must not carry a different answer from the flags
        // beside it — that is how the banner and the plugin card came to disagree.
        // activated, because enrichPluginInformation() only resolves license state for an installed
        // plugin — which is also the only kind InvalidLicenses classifies
        $this->plugins->setActivatedPluginNames(['PaidPlugin1']);
        $this->service->returnFixture('v2.0_plugins_PaidPlugin1_info.json');
        $this->consumerService->authenticate('123456789');
        $this->consumerService->returnFixture(
            'v2.0_consumer-num_users-201-access_token-consumer2_paid1.json'
        );

        $plugin = $this->plugins->getPluginInfo('PaidPlugin1', Plugins::CAMPAIGN_MEDIUM_OVERVIEW);

        $this->assertNotEmpty($plugin['consumer']['license']);
        $this->assertTrue($plugin['consumer']['license']['isExceeded']);
        $this->assertTrue($plugin['hasExceededLicense']);
    }

    public function testLicenseInformationReportsAnExceededLicenseFromTheConsumerResponse()
    {
        // the positive half of the precedence: the consumer response is what has to be able to say
        // "exceeded", because that is the state the plugin list's embedded copy can no longer be
        // trusted for. Without this, nothing pins hasExceededLicense === true via the consumer.
        $this->service->returnFixture('v2.0_plugins_PaidPlugin1_info.json');
        $this->consumerService->authenticate('123456789');
        $this->consumerService->returnFixture(
            'v2.0_consumer-num_users-201-access_token-consumer2_paid1.json'
        );

        $plugin = $this->plugins->getLicenseValidInfo('PaidPlugin1');

        $this->assertTrue($plugin['hasExceededLicense']);
        $this->assertFalse($plugin['isMissingLicense']);
    }

    public function testLicenseInformationPrefersTheConsumerOverTheCopyEmbeddedInThePlugin()
    {
        // PaidPlugin1's own entry carries no license, which is why
        // testGetLicenseValidInfoMissingLicense sees it as missing. The consumer response does
        // carry one, and that is the fresher answer: the plugin lists are cached for longer.
        $this->service->returnFixture('v2.0_plugins_PaidPlugin1_info.json');
        $this->consumerService->authenticate('123456789');
        $this->consumerService->returnFixture('v2.0_consumer-access_token-consumer2_paid1.json');

        $plugin = $this->plugins->getLicenseValidInfo('PaidPlugin1');

        $this->assertFalse($plugin['isMissingLicense']);
        $this->assertFalse($plugin['hasExceededLicense']);
    }

    public function testLicenseInformationFallsBackToTheEmbeddedCopyWhenTheConsumerSaysNothing()
    {
        // an instance that cannot reach the Marketplace, or a consumer holding no license for this
        // plugin, has to behave exactly as it did before the consumer lookup was added
        $this->service->returnFixture('v2.0_plugins_PaidPlugin1_info.json');
        $this->consumerService->authenticate('123456789');
        $this->consumerService->returnFixture('v2.0_consumer-access_token-validbutnolicense.json');

        $plugin = $this->plugins->getLicenseValidInfo('PaidPlugin1');

        $this->assertTrue($plugin['isMissingLicense']);
    }

    public function testGetLicenseValidInfoShouldEnrichLicenseInformation()
    {
        $this->service->returnFixture('v2.0_plugins_Barometer_info.json');
        $plugin = $this->plugins->getLicenseValidInfo('PaidPlugin1');

        unset($plugin['versions']);

        $expected =  [
            'hasExceededLicense' => false,
            'isMissingLicense' => false,
        ];
        $this->assertEquals($expected, $plugin);
    }

    public function testGetLicenseValidInfoMissingLicense()
    {
        $this->service->returnFixture('v2.0_plugins_PaidPlugin1_info.json');
        $plugin = $this->plugins->getLicenseValidInfo('PaidPlugin1');

        unset($plugin['versions']);

        $expected =  [
            'hasExceededLicense' => false,
            'isMissingLicense' => true,
        ];
        $this->assertEquals($expected, $plugin);
    }

    public function testGetLicenseValidInfoValidLicense()
    {
        $this->service->returnFixture('v2.0_consumer-access_token-consumer2_paid1.json');
        $plugin = $this->plugins->getLicenseValidInfo('Barometer');

        unset($plugin['versions']);

        $expected =  [
            'hasExceededLicense' => false,
            'isMissingLicense' => false,
        ];
        $this->assertEquals($expected, $plugin);
    }

    public function testGetLicenseValidInfoNotInstalledPluginShouldCallCorrectService()
    {
        $this->plugins->getLicenseValidInfo('Barometer');
        $this->assertSame('plugins/Barometer/info', $this->service->action);
    }

    public function testGetPluginInfoNoSuchPluginExists()
    {
        $plugin = $this->plugins->getPluginInfo('fooBarBaz');
        $this->assertSame([], $plugin);
    }

    public function testGetPluginInfoNotInstalledPluginShouldEnrichPluginInformation()
    {
        Fixture::loadAllTranslations();

        $this->service->returnFixture('v2.0_plugins_Barometer_info.json');
        $plugin = $this->plugins->getPluginInfo('Barometer');

        unset($plugin['versions']);

        $expected =  [
            'name' => 'Barometer',
            'displayName' => 'Barometer',
            'owner' => 'halfdan',
            'description' => 'Live Plugin that shows the current number of visitors on the page.',
            'homepage' => 'http://github.com/halfdan/piwik-barometer-plugin',
            'createdDateTime' => '2014-12-23 00:38:20',
            'donate' =>
                 [
                    'bitcoin' => null,
                ],
            'support' =>
                 [
                         [
                            'name' => 'Documentation',
                            'key' => 'docs',
                            'value' => 'https://barometer.org/docs/',
                            'type' => 'url',
                         ],
                         [
                            'name' => 'Wiki',
                            'key' => 'wiki',
                            'value' => 'https://github.com/barometer/piwik/wiki',
                            'type' => 'url',
                         ],
                         [
                            'name' => 'Forum',
                            'key' => 'forum',
                            'value' => 'https://baromter.forum.org',
                            'type' => 'url',
                         ],
                         [
                            'name' => 'Email',
                            'key' => 'email',
                            'value' => 'barometer@example.com',
                            'type' => 'email',
                         ],
                         [
                            'name' => 'IRC',
                            'key' => 'irc',
                            'value' => 'irc://freenode/baromter',
                            'type' => 'text',
                         ],
                         [
                            'name' => 'Issues / Bugs',
                            'key' => 'issues',
                            'value' => 'https://github.com/barometer/issues',
                            'type' => 'url',
                         ],
                         [
                            'name' => 'Source',
                            'key' => 'source',
                            'value' => 'https://github.com/barometer/piwik/',
                            'type' => 'url',
                         ],
                         [
                            'name' => 'RSS',
                            'key' => 'rss',
                            'value' => 'https://barometer.org/feed/',
                            'type' => 'url',
                         ],
                ],
            'isTheme' => false,
            'keywords' =>  ['barometer','live',],
            'basePrice' => 0,
            'authors' =>
                 [ [
                    'name' => 'Fabian Becker',
                    'email' => 'test8@example.com',
                    'homepage' => 'http://geekproject.eu',
                 ],],
            'repositoryUrl' => 'https://github.com/halfdan/piwik-barometer-plugin',
            'lastUpdatedRaw' => '2014-12-23 00:41:21',
            'lastUpdated' => 'Dec 23, 2014',
            'latestVersion' => '0.5.0',
            'numDownloads' => 0,
            'screenshots' =>
                 [
                    'https://plugins.piwik.org/Barometer/images/0.5.0/piwik-barometer-01.png',
                    'https://plugins.piwik.org/Barometer/images/0.5.0/piwik-barometer-02.png',
                ],
            'coverImage' => 'plugins/Marketplace/images/categories/uncategorised.png',
            'previews' =>
                 [ [
                    'type' => 'demo',
                    'provider' => 'link',
                    'url' => 'https://demo.piwik.org',
                 ],],
            'activity' =>
                 [
                    'numCommits' => '31',
                    'numContributors' => '3',
                    'lastCommitDate' => null,
                ],
            'featured' => false,
            'isFree' => true,
            'isPaid' => false,
            'isCustomPlugin' => false,
            'shop' => null,
            'isDownloadable' => true,
            'consumer' =>  ['license' => null,],
            'isInstalled' => false,
            'isActivated' => false,
            'isInvalid' => true,
            'canBeUpdated' => false,
            'hasExceededLicense' => false,
            'missingRequirements' => [],
            'isMissingLicense' => false,
            'changelog' => [
                'url' => 'http://plugins.piwik.org/Barometer/changelog',
            ],
            'canBePurchased' => false,
            'isNewBundle' => false,
            'isEligibleForFreeTrial' => false,
            'priceFrom' => null,
            'numDownloadsPretty' => '0',
            'hasDownloadLink' => true,
            'licenseStatus' => '',
            'category' => 'customisation',
            'categories' => [],
            'promotions' => [],
        ];
        $this->assertEquals($expected, $plugin);
    }

    public function testGetPluginInfoNotInstalledPluginShouldCallCorrectService()
    {
        $this->plugins->getPluginInfo('Barometer');
        $this->assertSame('plugins/Barometer/info', $this->service->action);
    }

    /**
     * The pair below has to be read together: both let the consumer answer, and they differ only in
     * whether the Marketplace suppressed the plugin's trial. Without an answering consumer neither
     * proves anything, because {@link Plugins::getCurrentLicenseFor()} then falls back to the
     * embedded copy and reaches the right verdict for the wrong reason.
     */
    public function testGetPluginInfoOffersATrialWhenTheConsumerHoldsNoLicenceForThePlugin(): void
    {
        $this->letTheConsumerAnswerHoldingNoLicences();
        $this->service->returnFixture('v2.0_plugins_PaidPlugin1_info.json');

        $plugin = $this->plugins->getPluginInfo('PaidPlugin1');

        self::assertTrue($plugin['isEligibleForFreeTrial']);
    }

    public function testGetPluginInfoKeepsTheMarketplacesTrialSuppression(): void
    {
        $this->letTheConsumerAnswerHoldingNoLicences();
        // identical to the fixture above but for consumer.license, which the Marketplace sets to a
        // scalar for BusinessBundle and EnterpriseBundle to keep them out of the free trial flow.
        // The consumer endpoint only ever carries real licence rows, so it cannot express this and
        // must not be allowed to override it into "no licence, so offer a trial".
        $this->service->returnFixture('v2.0_plugins_PaidPlugin1_info-license-suppressed.json');

        $plugin = $this->plugins->getPluginInfo('PaidPlugin1');

        self::assertFalse($plugin['isEligibleForFreeTrial']);
    }

    public function testLicenseStatusFallsBackToTheEmbeddedCopyWhenTheMarketplaceCannotBeReached(): void
    {
        // not authenticated, so the consumer lookup has no answer. The cached plugin's own copy
        // says Active, and reading the missing answer as "no license" would show it as unowned
        $this->service->returnFixture('v2.0_plugins_PaidPlugin1_info-access_token-consumer3_paid1_custom2.json');

        $plugin = $this->plugins->getPluginInfo('PaidPlugin1');

        self::assertFalse($plugin['isInstalled']);
        self::assertSame('Active', $plugin['licenseStatus']);
    }

    public function testLicenseStatusPrefersTheConsumerOverTheEmbeddedCopy(): void
    {
        // the same embedded Active license, but a consumer that answers holding none: the plugin
        // lists are cached for longer, so the consumer is the fresher answer
        $this->letTheConsumerAnswerHoldingNoLicences();
        $this->service->returnFixture('v2.0_plugins_PaidPlugin1_info-access_token-consumer3_paid1_custom2.json');

        $plugin = $this->plugins->getPluginInfo('PaidPlugin1');

        self::assertSame('', $plugin['licenseStatus']);
    }

    public function testLicenseStatusIgnoresTheMarketplacesTrialSuppression(): void
    {
        // the scalar that keeps a bundle out of the trial flow is not a license row with a status
        $this->service->returnFixture('v2.0_plugins_PaidPlugin1_info-license-suppressed.json');

        $plugin = $this->plugins->getPluginInfo('PaidPlugin1');

        self::assertSame('', $plugin['licenseStatus']);
    }

    private function letTheConsumerAnswerHoldingNoLicences(): void
    {
        // authenticated, or Client::getConsumer() short circuits and the licences read as unknown
        $this->consumerService->authenticate('123456789');
        $this->consumerService->returnFixture('v2.0_consumer-access_token-validbutnolicense.json');
    }

    /**
     * @dataProvider getPluginInfoShouldSetFreeTrialEligibilityTestData
     */
    public function testGetPluginInfoShouldSetFreeTrialEligibility(
        string $pluginName,
        string $fixtureName,
        bool $isEligibleForFreeTrial
    ): void {
        $this->service->returnFixture($fixtureName);

        $plugin = $this->plugins->getPluginInfo($pluginName);

        self::assertArrayHasKey('isEligibleForFreeTrial', $plugin);
        self::assertSame($isEligibleForFreeTrial, $plugin['isEligibleForFreeTrial']);
    }

    /**
     * @return iterable<string, array<string>>
     */
    public function getPluginInfoShouldSetFreeTrialEligibilityTestData(): iterable
    {
        yield 'free plugin' => [
            'Barometer',
            'v2.0_plugins_Barometer_info.json',
            false,
        ];

        yield 'paid plugin, no prior license' => [
            'PaidPlugin1',
            'v2.0_plugins_PaidPlugin1_info.json',
            true,
        ];

        yield 'paid plugin, with prior license' => [
            'PaidPlugin1',
            'v2.0_plugins_PaidPlugin1_info-access_token-consumer3_paid1_custom2.json',
            false,
        ];

        yield 'bundle the marketplace flagged as sold directly' => [
            'NewBundle1',
            'v2.0_plugins_NewBundle1_info.json',
            false,
        ];

        // without the flag nothing changes: the bundle keeps the free-trial flow it had before
        yield 'bundle the marketplace did not flag' => [
            'LegacyBundle1',
            'v2.0_plugins_LegacyBundle1_info.json',
            true,
        ];
    }

    /**
     * @dataProvider getPluginInfoShouldSetNewBundleFlagTestData
     */
    public function testGetPluginInfoShouldSetNewBundleFlag(
        string $pluginName,
        string $fixtureName,
        bool $isNewBundle
    ): void {
        $this->service->returnFixture($fixtureName);

        $plugin = $this->plugins->getPluginInfo($pluginName);

        self::assertArrayHasKey('isNewBundle', $plugin);
        self::assertSame($isNewBundle, $plugin['isNewBundle']);
    }

    /**
     * @return iterable<string, array<string|bool>>
     */
    public function getPluginInfoShouldSetNewBundleFlagTestData(): iterable
    {
        yield 'plugin that is no bundle' => [
            'PaidPlugin1',
            'v2.0_plugins_PaidPlugin1_info.json',
            false,
        ];

        yield 'bundle the marketplace flagged as sold directly' => [
            'NewBundle1',
            'v2.0_plugins_NewBundle1_info.json',
            true,
        ];

        yield 'bundle the marketplace did not flag' => [
            'LegacyBundle1',
            'v2.0_plugins_LegacyBundle1_info.json',
            false,
        ];
    }

    /**
     * @dataProvider getSupportsNewBundlesTestData
     */
    public function testSupportsNewBundlesGatesOnTheCoreVersion(string $coreVersion, bool $expected): void
    {
        self::assertSame($expected, Plugins::supportsNewBundles($coreVersion));
    }

    /**
     * @return iterable<string, array<string|bool>>
     */
    public function getSupportsNewBundlesTestData(): iterable
    {
        yield 'older minor' => ['5.13.9', false];
        // PHP orders pre-releases alpha < beta < rc < release, and the branch this ships in
        // reports 5.14.0-alpha while in development, so it has to count as supported
        yield 'alpha of the supported version' => ['5.14.0-alpha', true];
        yield 'beta of the supported version' => ['5.14.0-b1', true];
        yield 'stable supported version' => ['5.14.0', true];
        yield 'later minor' => ['5.15.2', true];
        yield 'next major' => ['6.0.0-b1', true];
    }

    public function testGetPluginInfoSellsBundlesDirectlyOnThisCore(): void
    {
        // guards the bundle expectations below, which only hold while this core clears the gate
        self::assertTrue(
            Plugins::supportsNewBundles(),
            'Bundle expectations assume a core that sells bundles directly; running ' . Version::VERSION
        );

        $this->service->returnFixture('v2.0_plugins_NewBundle1_info.json');
        $plugin = $this->plugins->getPluginInfo('NewBundle1');

        self::assertTrue($plugin['isNewBundle']);
    }

    public function testGetPluginInfoIgnoresTheMarketplaceFlagOnAnUnsupportedCore(): void
    {
        // the flag alone is not enough; a core below the threshold keeps the old behaviour
        self::assertFalse(Plugins::supportsNewBundles('5.13.9'));
    }

    /**
     * @dataProvider getShopCampaignTaggingTestData
     */
    public function testGetPluginInfoTagsAddToCartLinksWithCampaignParameters(
        string $pluginName,
        string $fixtureName,
        string $expectedCampaign,
        string $expectedContent
    ): void {
        $this->service->returnFixture($fixtureName);

        $plugin = $this->plugins->getPluginInfo($pluginName, Plugins::CAMPAIGN_MEDIUM_OVERVIEW);

        self::assertNotEmpty($plugin['shop']['variations']);

        foreach ($plugin['shop']['variations'] as $variation) {
            $query = parse_url($variation['addToCartUrl'], PHP_URL_QUERY);
            parse_str($query, $params);

            self::assertSame($expectedCampaign, $params['mtm_campaign']);
            self::assertSame('in_app_marketplace', $params['mtm_group']);
            self::assertSame($expectedContent, $params['mtm_content']);
            self::assertSame('add_to_cart', $params['mtm_placement']);
            self::assertSame('app.marketplace.overview', $params['mtm_medium']);
            self::assertStringStartsWith('matomo_app_', $params['mtm_source']);

            // the variation the shop needs to identify the product must survive tagging
            self::assertArrayHasKey('add-to-cart', $params);
        }
    }

    /**
     * @return iterable<string, array<string>>
     */
    public function getShopCampaignTaggingTestData(): iterable
    {
        yield 'bundle gets the bundle campaign' => [
            'NewBundle1',
            'v2.0_plugins_NewBundle1_info.json',
            'app_bundles',
            'new_bundle1',
        ];
    }

    public function testGetPluginInfoTagsShopLinksWithTheRequestsPageWhenNoMediumIsNamed(): void
    {
        $_GET['module'] = 'CorePluginsAdmin';
        $_GET['action'] = 'plugins';

        $this->service->returnFixture('v2.0_plugins_NewBundle1_info.json');

        $plugin = $this->plugins->getPluginInfo('NewBundle1');

        self::assertNotEmpty($plugin['shop']['variations']);

        foreach ($plugin['shop']['variations'] as $variation) {
            parse_str((string) parse_url($variation['addToCartUrl'], PHP_URL_QUERY), $params);

            self::assertSame('app.corepluginsadmin.plugins', $params['mtm_medium']);
        }

        unset($_GET['module'], $_GET['action']);
    }

    public function testGetPriceFromWithCampaignParametersTagsTheCartLinkWithThePageItIsShownOn(): void
    {
        $_GET['module'] = 'Marketplace';
        $_GET['action'] = 'manageRequests';

        try {
            $plugin = json_decode($this->service->getFixtureContent('v2.0_plugins_NewBundle1_info.json'), true);
            $priceFrom = $this->plugins->getPriceFromWithCampaignParameters($plugin);
        } finally {
            unset($_GET['module'], $_GET['action']);
        }

        parse_str((string) parse_url($priceFrom['addToCartUrl'], PHP_URL_QUERY), $params);

        self::assertSame('app.marketplace.managerequests', $params['mtm_medium']);
        self::assertSame('add_to_cart', $params['mtm_placement']);
        self::assertArrayHasKey('add-to-cart', $params);
    }

    public function testGetCartLinkForUsersLinksTheVariationTheMarketplaceRecommends(): void
    {
        $this->letTheConsumerAnswerHoldingNoLicences();
        $service = $this->service;
        $this->service->setOnDownloadCallback(static function () use ($service) {
            $plugin = json_decode($service->getFixtureContent('v2.0_plugins_PaidPlugin1_info.json'), true);
            $plugin['shop']['variations'][2]['recommended'] = true;

            return json_encode($plugin);
        });

        $cartLink = $this->plugins->getCartLinkForUsers(['name' => 'PaidPlugin1']);

        self::assertStringStartsWith('https://plugins.piwik.org/PaidPlugin1?add-to-cart=m&currency=EUR', $cartLink['url']);
        self::assertTrue($cartLink['offersFreeTrial']);
    }

    public function testGetCartLinkForUsersLinksTheCheapestVariationWithoutARecommendation(): void
    {
        $this->service->returnFixture('v2.0_plugins_PaidPlugin1_info-license-suppressed.json');

        $cartLink = $this->plugins->getCartLinkForUsers(['name' => 'PaidPlugin1']);

        self::assertStringStartsWith('https://plugins.piwik.org/PaidPlugin1?add-to-cart=s&currency=EUR', $cartLink['url']);
        self::assertFalse($cartLink['offersFreeTrial']);
    }

    public function testGetCartLinkForUsersOffersTheTrialOfANewBundle(): void
    {
        $this->service->returnFixture('v2.0_plugins_NewBundle1_info.json');

        self::assertTrue($this->plugins->getCartLinkForUsers(['name' => 'NewBundle1'])['offersFreeTrial']);
    }

    public function testGetCartLinkForUsersFallsBackToTheListedPriceWhenThePluginInfoIsMissing(): void
    {
        $this->service->throwException(new \Exception('The Marketplace cannot be reached'));
        $plugin = json_decode($this->service->getFixtureContent('v2.0_plugins_PaidPlugin1_info.json'), true);

        $cartLink = $this->plugins->getCartLinkForUsers($plugin);

        self::assertStringStartsWith('https://plugins.piwik.org/PaidPlugin1?add-to-cart=s&currency=EUR', $cartLink['url']);
        self::assertFalse($cartLink['offersFreeTrial']);
    }

    public function testGetPluginInfoLeavesNonMatomoShopLinksUntouched(): void
    {
        // this fixture's cart links point at plugins.piwik.org, which is not a Matomo shop domain
        $this->service->returnFixture('v2.0_plugins_PaidPlugin1_info.json');

        $plugin = $this->plugins->getPluginInfo('PaidPlugin1');

        self::assertNotEmpty($plugin['shop']['variations']);

        foreach ($plugin['shop']['variations'] as $variation) {
            self::assertStringNotContainsString('mtm_campaign', $variation['addToCartUrl']);
        }
    }

    public function testSearchPluginsWithSearchAndNoPluginsFoundShouldCallCorrectApi()
    {
        $this->service->returnFixture('v2.0_plugins-query-nomatchforthisquery.json');
        $this->plugins->setPluginsHavingUpdateCache([]);
        $plugins = $this->plugins->searchPlugins($query = 'nomatchforthisquery', $sort = Sort::DEFAULT_SORT, $themesOnly = false);

        $this->assertSame([], $plugins);
        $this->assertSame('plugins', $this->service->action);

        $params = [
            'keywords' => '',
            'purchase_type' => '',
            'query' => 'nomatchforthisquery',
            'sort' => Sort::DEFAULT_SORT,
            'release_channel' => 'latest_stable',
            'prefer_stable' => 1,
            'piwik' => '2.16.3',
            'php' => '8.2.99',
            'mysql' => '5.7.1',
            'num_users' => 5,
            'num_websites' => 21,
            'uid' => self::TEST_UNIQUE_ID,
        ];
        $this->assertSame($params, $this->service->params);
    }

    public function testSearchThemesShouldCallCorrectApi()
    {
        $this->service->returnFixture('v2.0_themes.json');
        $this->plugins->setPluginsHavingUpdateCache([]);
        $plugins = $this->plugins->searchPlugins($query = '', $sort = Sort::DEFAULT_SORT, $themesOnly = true);

        $this->assertCount(8, $plugins);
        $this->assertSame('AnotherBlackTheme', $plugins[0]['name']);
        $this->assertSame('themes', $this->service->action);

        $params = [
            'keywords' => '',
            'purchase_type' => '',
            'query' => '',
            'sort' => Sort::DEFAULT_SORT,
            'release_channel' => 'latest_stable',
            'prefer_stable' => 1,
            'piwik' => '2.16.3',
            'php' => '8.2.99',
            'mysql' => '5.7.1',
            'num_users' => 5,
            'num_websites' => 21,
            'uid' => self::TEST_UNIQUE_ID,
        ];
        $this->assertSame($params, $this->service->params);
    }

    public function testSearchPluginsManyPluginsFoundShouldEnrichAll()
    {
        $this->service->returnFixture('v2.0_plugins.json');
        $plugins = $this->plugins->searchPlugins($query = '', $sort = Sort::DEFAULT_SORT, $themesOnly = false);

        $this->assertCount(47, $plugins);
        $names = array_map(function ($plugin) {
            return $plugin['name'];
        }, $plugins);
        $this->assertSame($this->getExpectedPluginNames(), $names);

        foreach ($plugins as $plugin) {
            $name = $plugin['name'];
            $this->assertFalse($plugin['isTheme']);
            $this->assertNotEmpty($plugin['homepage']);

            $piwikProCampaign = 'pk_campaign=App_ProfessionalServices&pk_medium=Marketplace&pk_source=Matomo_App';

            if ($name === 'SecurityInfo') {
                $this->assertTrue($plugin['isFree']);
                $this->assertFalse($plugin['isPaid']);
                $this->assertTrue(in_array($plugin['isInstalled'], [true, false], true));
                $this->assertFalse($plugin['isInvalid']);
                $this->assertTrue(isset($plugin['canBeUpdated']));
                $this->assertSame([], $plugin['missingRequirements']);
                $this->assertSame(Plugin\Manager::getInstance()->isPluginActivated('SecurityInfo'), $plugin['isActivated']);
            } elseif ($name === 'SimplePageBuilder') {
                // should add campaign parameters if Piwik PRO plugin
                $this->assertSame('https://github.com/PiwikPRO/SimplePageBuilder?' . $piwikProCampaign . '&pk_content=SimplePageBuilder', $plugin['homepage']);
            }

            if ($plugin['owner'] === 'PiwikPRO') {
                self::assertStringContainsString($piwikProCampaign, $plugin['homepage']);
            } else {
                self::assertStringNotContainsString($piwikProCampaign, $plugin['homepage']);
            }
        }
    }

    public function testSearchPluginsAnswersTheMarketplacesCoverImagePlaceholdersWithLocalOnes()
    {
        $fixture = json_decode($this->service->getFixtureContent('v2.0_plugins.json'), true);

        // both of the Marketplace's own stand-ins - the generic one and a category one - are
        // placeholders, so both are replaced; a real screenshot is left alone
        $overrides = [
            'SecurityInfo' => ['coverImage' => 'https://plugins.piwik.org/img/categories/uncategorised.png'],
            'CustomAlerts' => ['coverImage' => 'https://plugins.piwik.org/img/categories/insights.png'],
            'Barometer' => ['coverImage' => 'https://plugins.piwik.org/img/categories/insights.png'],
            'TreemapVisualization' => [
                'coverImage' => 'https://plugins.piwik.org/TreemapVisualization/images/1.0.1/_cover.png',
            ],
        ];

        foreach ($fixture['plugins'] as $index => $plugin) {
            if (isset($overrides[$plugin['name']])) {
                $fixture['plugins'][$index] = array_merge($plugin, $overrides[$plugin['name']]);
            }
        }

        $this->service->setOnFetchCallback(function () use ($fixture) {
            return $fixture;
        });

        $enriched = [];
        foreach ($this->plugins->searchPlugins('', Sort::DEFAULT_SORT, false) as $plugin) {
            $enriched[$plugin['name']] = $plugin['coverImage'];
        }

        $uncategorised = 'plugins/Marketplace/images/categories/uncategorised.png';

        // the generic stand-in, a category one and none at all all land on the same fallback,
        // whoever owns the plugin: SecurityInfo and CustomAlerts are Matomo's, Barometer is not
        $this->assertSame($uncategorised, $enriched['SecurityInfo']);
        $this->assertSame($uncategorised, $enriched['CustomAlerts']);
        $this->assertSame($uncategorised, $enriched['Barometer']);
        $this->assertSame($uncategorised, $enriched['PaidPlugin1']);
        // a real screenshot is the one thing that survives
        $this->assertSame(
            $overrides['TreemapVisualization']['coverImage'],
            $enriched['TreemapVisualization']
        );
    }

    public function testGetAllPaidPluginsShouldFetchOnlyPaidPlugins()
    {
        $this->plugins->getAllPaidPlugins();
        $this->assertSame('plugins', $this->service->action);
        $this->assertSame(PurchaseType::TYPE_PAID, $this->service->params['purchase_type']);
        $this->assertSame('', $this->service->params['query']);
    }

    public function testGetAllFreePluginsShouldFetchOnlyFreePlugins()
    {
        $this->plugins->getAllFreePlugins();
        $this->assertSame('plugins', $this->service->action);
        $this->assertSame(PurchaseType::TYPE_FREE, $this->service->params['purchase_type']);
        $this->assertSame('', $this->service->params['query']);
    }

    public function testGetAllPluginsShouldFetchFreeAndPaidPlugins()
    {
        $this->plugins->getAllPlugins();
        $this->assertSame('plugins', $this->service->action);
        $this->assertSame(PurchaseType::TYPE_ALL, $this->service->params['purchase_type']);
        $this->assertSame('', $this->service->params['query']);
    }

    public function testGetAllThemesShouldFetchFreeAndPaidThemes()
    {
        $this->plugins->getAllThemes();
        $this->assertSame('themes', $this->service->action);
        $this->assertSame(PurchaseType::TYPE_ALL, $this->service->params['purchase_type']);
        $this->assertSame('', $this->service->params['query']);
    }

    public function testGetPluginInfoPreferringListServesAListedPluginWithoutItsOwnRequest()
    {
        $this->service->returnFixture([
            'v2.0_plugins.json',
            'v2.0_plugins_checkUpdates-pluginspluginsnameAnonymousPi.json',
        ]);

        $this->warmOverviewLists();

        $apis = [];
        $this->service->setOnFetchCallback(function ($action) use (&$apis) {
            $apis[] = $action;
        });

        $plugin = $this->plugins->getPluginInfoPreferringList('TreemapVisualization');

        $this->assertSame('TreemapVisualization', $plugin['name']);
        // the details modal used to pay a round trip to the Marketplace the first time each plugin
        // was opened, for a payload the cached plugin list already holds
        $this->assertNotContains('plugins/TreemapVisualization/info', $apis);
    }

    public function testGetPluginInfoPreferringListFallsBackForAPluginTheListsOmit()
    {
        // CustomReports is in neither list fixture, so the lookup scans the cached plugin list,
        // then the cached theme list, then asks for the plugin directly and enriches just that one
        $this->service->returnFixture([
            'v2.0_plugins.json',
            'v2.0_themes.json',
            'system_v2.0_plugins_CustomReports_info.json',
            'v2.0_plugins_checkUpdates-pluginspluginsnameAnonymousPi.json',
        ]);

        $this->warmOverviewLists(true);

        $apis = [];
        $this->service->setOnFetchCallback(function ($action) use (&$apis) {
            $apis[] = $action;
        });

        $plugin = $this->plugins->getPluginInfoPreferringList('CustomReports');

        $this->assertContains('plugins/CustomReports/info', $apis);
        $this->assertSame('CustomReports', $plugin['name']);
    }

    public function testGetPluginInfoPreferringListAsksAboutAnUpdateTheCachedListDoesNotYetKnow()
    {
        $this->service->returnFixture(['v2.0_plugins.json']);
        $this->warmOverviewLists();

        $apis = [];
        $this->service->setOnFetchCallback(function ($action) use (&$apis) {
            $apis[] = $action;

            if ('plugins/checkUpdates' !== $action) {
                return null;
            }

            $updates = json_decode(
                $this->service->getFixtureContent('v2.0_plugins_checkUpdates-pluginspluginsnameAnonymousPi.json'),
                true
            );

            foreach ($updates as &$update) {
                if ('TreemapVisualization' === $update['name']) {
                    $update['version'] = '4.0.2';
                }
            }

            return $updates;
        });
        $this->service->returnFixture(['system_v2.0_plugins_TreemapVisualization_info_piwik4.json']);

        $plugin = $this->plugins->getPluginInfoPreferringList('TreemapVisualization');

        $this->assertSame(['plugins/checkUpdates', 'plugins/TreemapVisualization/info'], $apis);
        $this->assertSame('4.0.2', $plugin['latestVersion']);
    }

    public function testGetPluginInfoPreferringListDoesNotAskAboutUpdatesForAPluginThatIsNotInstalled()
    {
        $this->service->returnFixture(['v2.0_plugins.json']);
        $this->warmOverviewLists();

        $apis = [];
        $this->service->setOnFetchCallback(function ($action) use (&$apis) {
            $apis[] = $action;
        });

        $plugin = $this->plugins->getPluginInfoPreferringList('Barometer');

        $this->assertSame([], $apis);
        $this->assertSame('Barometer', $plugin['name']);
    }

    public function testGetPluginInfoPreferringListDoesNotFetchTheListsWhenTheyAreNotCached()
    {
        $this->service->returnFixture([
            'system_v2.0_plugins_CustomReports_info.json',
            'v2.0_plugins_checkUpdates-pluginspluginsnameAnonymousPi.json',
        ]);

        $apis = [];
        $this->service->setOnFetchCallback(function ($action) use (&$apis) {
            $apis[] = $action;
        });

        $plugin = $this->plugins->getPluginInfoPreferringList('CustomReports');

        // a cold cache must not turn one plugin lookup into a download of both catalogues, which is
        // far more than the single info request the lookup replaces
        $this->assertNotContains('plugins', $apis);
        $this->assertNotContains('themes', $apis);
        $this->assertContains('plugins/CustomReports/info', $apis);
        $this->assertSame('CustomReports', $plugin['name']);
    }

    /**
     * The overview page fetches these lists before any details modal can be opened, so a test about
     * preferring them has to put them in the cache the same way the page does.
     *
     * The client is rebuilt with a cache that retains responses first. The mock client's default
     * keeps nothing, so the warmed lists would otherwise not be there to be preferred and the
     * lookup would fall back to a per plugin request.
     */
    private function warmOverviewLists(bool $themesToo = false): void
    {
        $this->marketplaceClient = Client::build($this->service, new Lazy(new ArrayCache()));
        $this->plugins = new Plugins(
            $this->marketplaceClient,
            new Consumer(Client::build($this->consumerService)),
            new Advertising()
        );

        $this->marketplaceClient->searchForPlugins('', '', Sort::DEFAULT_SORT, PurchaseType::TYPE_ALL);

        if ($themesToo) {
            $this->marketplaceClient->searchForThemes('', '', Sort::DEFAULT_SORT, PurchaseType::TYPE_ALL);
        }
    }

    public function testSearchPluginsShouldNotRequestPluginInfoForEveryPluginHavingUpdate()
    {
        $this->service->returnFixture([
            'v2.0_plugins.json',
            'v2.0_plugins_checkUpdates-pluginspluginsnameAnonymousPi.json',
        ]);

        $apis = [];
        $this->service->setOnFetchCallback(function ($action) use (&$apis) {
            $apis[] = $action;
        });

        $this->plugins->searchPlugins($query = '', Sort::DEFAULT_SORT, $themesOnly = false);

        // enriching the list must not resolve each updatable plugin's info, which used to cost one
        // extra request per plugin having an update
        $this->assertSame(['plugins', 'plugins/checkUpdates'], $apis);
    }

    public function testEnrichedPluginKeepsASortableDateAlongsideTheDisplayedOne()
    {
        $this->service->returnFixture('v2.0_plugins.json');
        $plugins = $this->plugins->searchPlugins($query = '', $sort = Sort::DEFAULT_SORT, $themesOnly = false);

        self::assertNotEmpty($plugins);

        $checked = 0;

        foreach ($plugins as $plugin) {
            self::assertArrayHasKey('lastUpdatedRaw', $plugin, $plugin['name']);

            if (empty($plugin['lastUpdatedRaw'])) {
                continue;
            }

            self::assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2}/',
                $plugin['lastUpdatedRaw'],
                sprintf('%s carries a display string where the sortable date belongs', $plugin['name'])
            );
            self::assertNotSame(
                $plugin['lastUpdated'],
                $plugin['lastUpdatedRaw'],
                sprintf('%s was never given a localised display date', $plugin['name'])
            );

            $checked++;
        }

        self::assertGreaterThan(0, $checked, 'no plugin in the fixture carries a last updated date');
    }

    public function testEnrichedPluginCarriesThePromotionPositionsItIsListedAt()
    {
        $this->service->setOnFetchCallback(function ($action) {
            if ('plugins' !== $action) {
                return null;
            }

            return ['plugins' => [
                $this->promotedPlugin('CustomReports', ['featured' => 0, 'bestselling' => 1]),
                $this->promotedPlugin('UsersFlow', ['bestselling' => 4]),
                $this->promotedPlugin('Bandwidth', []),
                // a response cached before the field existed, which has to read as "no promotions"
                // rather than reaching the client as a missing key the grouping would have to guard
                $this->promotedPlugin('LogViewer', null),
            ]];
        });

        $plugins = array_column(
            $this->plugins->searchPlugins($query = '', $sort = Sort::DEFAULT_SORT, $themesOnly = false),
            'promotions',
            'name'
        );

        self::assertSame(['featured' => 0, 'bestselling' => 1], $plugins['CustomReports']);
        self::assertSame(['bestselling' => 4], $plugins['UsersFlow']);
        self::assertSame([], $plugins['Bandwidth']);
        self::assertSame([], $plugins['LogViewer']);
    }

    /**
     * The positions cross a trust boundary and are read as numbers by the client, which orders the
     * rows on them. Anything that is not one is dropped rather than coerced: a slug left in the
     * response with a null position would otherwise sort to the front of Featured.
     */
    public function testEnrichedPluginDropsPromotionEntriesThatAreNotPositions()
    {
        $this->service->setOnFetchCallback(function ($action) {
            if ('plugins' !== $action) {
                return null;
            }

            return ['plugins' => [
                $this->promotedPlugin('CustomReports', [
                    'featured' => '3',
                    'bestselling' => null,
                    'newest' => 'first',
                    '' => 2,
                ]),
                $this->promotedPlugin('UsersFlow', 'featured'),
            ]];
        });

        $plugins = array_column(
            $this->plugins->searchPlugins($query = '', $sort = Sort::DEFAULT_SORT, $themesOnly = false),
            'promotions',
            'name'
        );

        self::assertSame(['featured' => 3], $plugins['CustomReports']);
        self::assertSame([], $plugins['UsersFlow']);
    }

    public function testEnrichedBundleCarriesItsSeatTierForTheCard()
    {
        $this->service->setOnFetchCallback(function ($action) {
            if ('plugins' !== $action) {
                return null;
            }

            return ['plugins' => [
                $this->bundleWithSeatTier('TeamBundle', 'Up to 4 users monthly', 'Up to 4 users'),
                $this->bundleWithSeatTier('BusinessBundle', 'Up to 20 users monthly', 'Up to 20 users'),
                $this->bundleWithSeatTier('EnterpriseBundle', 'Up to 50 users monthly', 'Up to 50 users'),
                $this->bundleWithSeatTier('UnlimitedBundle', 'Unlimited users.', 'Unlimited users.'),
                $this->bundleWithSeatTier('CustomReports', 'Up to 4 users', 'Up to 50 users', false),
            ]];
        });

        $plugins = array_column(
            $this->plugins->searchPlugins($query = '', $sort = Sort::DEFAULT_SORT, $themesOnly = false),
            null,
            'name'
        );

        self::assertSame(4, $plugins['TeamBundle']['bundleSeats']);
        self::assertSame(20, $plugins['BusinessBundle']['bundleSeats']);
        self::assertSame(50, $plugins['EnterpriseBundle']['bundleSeats']);
        self::assertArrayNotHasKey('bundleSeats', $plugins['UnlimitedBundle']);
        self::assertArrayNotHasKey('bundleSeats', $plugins['CustomReports']);
    }

    /**
     * A bundle sold at all three tiers is one product with six variations, as ContentBundle and
     * TrackingBundle are in the Marketplace's own system tests. The card carries no price to say
     * which tier it is quoting, so a bundle whose variations disagree gets no seat label at all -
     * rather than the priced-from tier's, which would read "Up to 4 users" on every such bundle.
     */
    public function testEnrichedBundleHasNoSeatTierWhenItsVariationsDisagree()
    {
        $this->service->setOnFetchCallback(function ($action) {
            if ('plugins' !== $action) {
                return null;
            }

            return ['plugins' => [
                $this->bundleWithSeatTier('ContentBundle', 'Up to 4 users', '5 to 15 users'),
                $this->bundleWithSeatTier('TrackingBundle', 'Up to 4 users', 'Unlimited users'),
            ]];
        });

        $plugins = array_column(
            $this->plugins->searchPlugins($query = '', $sort = Sort::DEFAULT_SORT, $themesOnly = false),
            null,
            'name'
        );

        self::assertSame('Up to 4 users', $plugins['ContentBundle']['priceFrom']['name']);
        self::assertArrayNotHasKey('bundleSeats', $plugins['ContentBundle']);
        self::assertArrayNotHasKey('bundleSeats', $plugins['TrackingBundle']);
    }

    /**
     * A bundle priced at one tier - the shape the older Team, Business and Enterprise products
     * have - keeps its label, and the tier is read off the variations rather than off the price,
     * so it does not depend on which of them addPriceFrom() happened to pick.
     */
    public function testEnrichedBundleTakesItsSeatTierFromAgreeingVariations()
    {
        $this->service->setOnFetchCallback(function ($action) {
            if ('plugins' !== $action) {
                return null;
            }

            return ['plugins' => [
                $this->bundleWithSeatTier('TeamBundle', 'Up to 4 users monthly', 'Up to 4 users'),
            ]];
        });

        $plugins = $this->plugins->searchPlugins($query = '', $sort = Sort::DEFAULT_SORT, $themesOnly = false);

        self::assertSame('Up to 4 users monthly', $plugins[0]['priceFrom']['name']);
        self::assertSame(4, $plugins[0]['bundleSeats']);
    }

    /**
     * A bundle as the Marketplace sends it, trimmed to what enrichment reads. $cheapestVariation
     * is the one addPriceFrom() picks, and it is deliberately not listed first. The two names are
     * separate parameters so that a bundle whose variations disagree on the tier can be pinned.
     */
    private function bundleWithSeatTier(
        string $name,
        string $cheapestVariation,
        string $otherVariation,
        bool $isBundle = true
    ): array {
        return [
            'name' => $name,
            'displayName' => $name,
            'owner' => 'InnoCraft',
            'isDownloadable' => false,
            'isBundle' => $isBundle,
            'lastUpdated' => '2026-06-02 21:42:40',
            'shop' => [
                'url' => 'https://plugins.matomo.org/' . $name,
                'variations' => [
                    ['name' => $otherVariation, 'period' => 'year', 'cheapest' => false],
                    ['name' => $cheapestVariation, 'period' => 'month', 'cheapest' => true],
                ],
            ],
        ];
    }

    /**
     * A plugin as the Marketplace sends it, trimmed to what enrichment reads, carrying the
     * promotions given. Pass null for a response from before the field existed.
     *
     * @param array<string, mixed>|string|null $promotions
     * @return array<string, mixed>
     */
    private function promotedPlugin(string $name, $promotions): array
    {
        $plugin = [
            'name' => $name,
            'displayName' => $name,
            'owner' => 'InnoCraft',
            'isDownloadable' => false,
            'lastUpdated' => '2026-06-02 21:42:40',
            'shop' => ['url' => 'https://plugins.matomo.org/' . $name, 'variations' => []],
        ];

        if (null !== $promotions) {
            $plugin['promotions'] = $promotions;
        }

        return $plugin;
    }

    public function testSearchPluginsShouldFlagUpdatablePluginsFromTheUpdateSummary()
    {
        $this->service->returnFixture([
            'v2.0_plugins.json',
            'v2.0_plugins_checkUpdates-pluginspluginsnameAnonymousPi.json',
        ]);

        $plugins = $this->plugins->searchPlugins($query = '', Sort::DEFAULT_SORT, $themesOnly = false);

        $updatable = [];
        foreach ($plugins as $plugin) {
            if (!empty($plugin['canBeUpdated'])) {
                $updatable[$plugin['name']] = $plugin;
            }
        }

        // every plugin checkUpdates reports is flagged. getPluginsHavingUpdate() additionally drops
        // plugins whose info request comes back empty, but a plugin can only reach this list if it
        // passed the same isCustomPlugin filter the info request applies, so that pass is redundant
        // here and cost one request per updatable plugin
        $this->assertContains('TreemapVisualization', array_keys($updatable));

        $plugin = $updatable['TreemapVisualization'];
        $this->assertSame(
            'https://github.com/piwik/plugin-TreemapVisualization/commits/1.0.1',
            $plugin['repositoryChangelogUrl']
        );
        $this->assertSame(
            Plugin\Manager::getInstance()->getLoadedPlugin('TreemapVisualization')->getVersion(),
            $plugin['currentVersion']
        );
    }

    public function testGetPluginsHavingUpdateStillDropsAPluginWhoseInfoComesBackEmpty()
    {
        // the catalogue lists answer empty, so every reported update falls through to its own info
        // request the way it always did — and those answer empty too, so none may be listed. This is
        // the filter that keeps a custom or delisted plugin out of the plugins admin page and the
        // update notification email; resolving updates from the catalogue must not bypass it.
        $this->service->returnFixture(array_merge(
            ['v2.0_plugins_checkUpdates-pluginspluginsnameAnonymousPi.json'],
            array_fill(0, 2, 'emptyObjectResponse.json'),
            array_fill(0, 8, 'emptyObjectResponse.json')
        ));

        $this->assertSame([], $this->plugins->getPluginsHavingUpdate());
    }

    public function testGetPluginsHavingUpdateShouldReturnEnrichedPluginUpdatesForPluginsFoundOnTheMarketplace()
    {
        $this->service->returnFixture([
            'v2.0_plugins.json',
            'v2.0_themes.json',
            'v2.0_plugins_checkUpdates-pluginspluginsnameAnonymousPi.json',
        ]);

        $this->warmOverviewLists(true);

        $apis = [];
        $this->service->setOnFetchCallback(function ($action, $params) use (&$apis) {
            $apis[] = $action;
        });

        $updates = $this->plugins->getPluginsHavingUpdate();
        $pluginManager = Plugin\Manager::getInstance();
        $pluginName = 'TreemapVisualization';

        // every plugin checkUpdates reported is returned. The old fixture forced seven of the eight
        // to come back empty from their own info request, which no longer happens because they are
        // resolved from the catalogue instead.
        $this->assertCount(8, $updates);
        $this->assertArrayHasKey($pluginName, $updates);

        $plugin = $updates[$pluginName];
        $this->assertSame($pluginName, $plugin['name']);
        $this->assertSame($pluginManager->getLoadedPlugin($pluginName)->getVersion(), $plugin['currentVersion']);
        $this->assertSame($pluginManager->isPluginActivated($pluginName), $plugin['isActivated']);
        $this->assertSame([], $plugin['missingRequirements']);
        $this->assertSame('https://github.com/piwik/plugin-TreemapVisualization/commits/1.0.1', $plugin['repositoryChangelogUrl']);

        // the updates are resolved out of the already cached plugin and theme lists, so the only
        // request left is the update check itself. Asking about each plugin in turn used to cost one
        // request per plugin having an update.
        $this->assertSame(['plugins/checkUpdates'], $apis);

        $infoRequests = array_values(array_filter($apis, function ($action) {
            return (bool) preg_match('#^plugins/[^/]+/info$#', $action);
        }));
        $this->assertSame([], $infoRequests);
    }

    public function testGetPluginsHavingUpdateAsksAboutAnUpdateTheCachedListDoesNotYetKnow()
    {
        $this->service->returnFixture(['v2.0_plugins.json', 'v2.0_themes.json']);
        $this->warmOverviewLists(true);

        $apis = [];
        $this->service->setOnFetchCallback(function ($action) use (&$apis) {
            $apis[] = $action;

            if ('plugins/checkUpdates' !== $action) {
                return null;
            }

            $updates = json_decode(
                $this->service->getFixtureContent('v2.0_plugins_checkUpdates-pluginspluginsnameAnonymousPi.json'),
                true
            );

            foreach ($updates as &$update) {
                if ('TreemapVisualization' === $update['name']) {
                    $update['version'] = '4.0.2';
                }
            }

            return $updates;
        });
        $this->service->returnFixture(['system_v2.0_plugins_TreemapVisualization_info_piwik4.json']);

        $updates = $this->plugins->getPluginsHavingUpdate();

        $this->assertSame(['plugins/checkUpdates', 'plugins/TreemapVisualization/info'], $apis);
        $this->assertSame('4.0.2', $updates['TreemapVisualization']['latestVersion']);
    }

    private function getExpectedPluginNames()
    {
        return  [
            'AdminNotification',
            'AnonymousPiwikUsageMeasurement',
            'ApiGetWithSitesInfo',
            'Bandwidth',
            'Barometer',
            'Chat',
            'ClickHeat',
            'Counter',
            'CustomAlerts',
            'CustomDimensions',
            'CustomOptOut',
            'ExcludeByDDNS',
            'FeedAnnotation',
            'FlagCounter',
            'FreeMobileMessaging',
            'GoogleAuthenticator',
            'GrabGravatar',
            'IntranetGeoIP',
            'Ip2Hostname',
            'IP2Location',
            'IPv6Usage',
            'kDebug',
            'LdapConnection',
            'LdapVisitorInfo',
            'LiveTab',
            'LoginHttpAuth',
            'LoginRevokable',
            'LogViewer',
            'page2images-visual-link',
            'PaidPlugin1',
            'PerformanceInfo',
            'PerformanceMonitor',
            'QueuedTracking',
            'ReferrersManager',
            'RerUserDates',
            'SecurityInfo',
            'ServerMonitor',
            'ShibbolethLogin',
            'ShortcodeTracker',
            'SimpleSysMon',
            'SnoopyBehavioralScoring',
            'TasksTimetable',
            'TopPagesByActions',
            'TrackingCodeCustomizer',
            'TreemapVisualization',
            'UptimeRobotMonitor',
            'VisitorAvatar',
        ];
    }

    public function provideContainerConfig()
    {
        return [
            'dev.forced_plugin_update_result' => null,
        ];
    }
}
