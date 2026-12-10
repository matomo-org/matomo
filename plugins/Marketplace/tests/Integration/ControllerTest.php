<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Marketplace\tests\Integration;

use Piwik\Access;
use Piwik\Cache;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\DI;
use Piwik\Exception\NoPrivilegesException;
use Piwik\FrontController;
use Piwik\Http\BadRequestException;
use Piwik\Mail;
use Piwik\NoAccessException;
use Piwik\Nonce;
use Piwik\Notification;
use Piwik\Notification\Manager as NotificationManager;
use Piwik\Option;
use Piwik\Piwik;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Plugin\MetadataLoader;
use Piwik\Plugins\CorePluginsAdmin\PluginInstaller;
use Piwik\Plugins\CorePluginsAdmin\PluginInstallResults;
use Piwik\Plugins\Login\PasswordVerifier;
use Piwik\Plugins\Marketplace\Api\Service\Exception as ServiceException;
use Piwik\Plugins\Marketplace\Controller;
use Piwik\Plugins\Marketplace\Emails\PluginRequestDecidedEmail;
use Piwik\Plugins\Marketplace\LicenseKey;
use Piwik\Plugins\Marketplace\PluginTrial\RequestHistory;
use Piwik\Plugins\Marketplace\PluginTrial\Service as PluginTrialService;
use Piwik\Plugins\Marketplace\PluginTrial\UnsubscribeToken;
use Piwik\Plugins\Marketplace\tests\Framework\Mock\Service;
use Piwik\Plugins\Marketplace\UserSettings;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Settings\Storage\UserScopedSettingsAccessManager;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Url;

/**
 * @group Marketplace
 * @group ControllerTest
 * @group Plugins
 */
class ControllerTest extends IntegrationTestCase
{
    /**
     * @var array
     */
    private $originalGet = [];

    /**
     * @var Service
     */
    private $service;

    /**
     * @var string the list the 'plugins' action answers with, so a test can pick one that suits it
     */
    private $pluginsFixture = 'v2.0_plugins.json';

    private $invalidLicensesCacheKey = 'Marketplace_ExpiredPlugins';

    /**
     * @var array<string, string|array<string, mixed>|\Exception> what a plugin's info request is answered with:
     *      the name of a fixture, the decoded answer itself, or the exception the request fails with
     */
    private $pluginInfoAnswers = [];

    /**
     * @var string[] the plugins the installer was asked to install or update, in order
     */
    private $installedPlugins = [];

    private ?\Throwable $installFailure = null;

    /**
     * @var callable|null runs before a plugin's info request is answered
     */
    private $onPluginInfoRequest = null;

    /**
     * @var PluginRequestDecidedEmail[]
     */
    private $decisionEmails = [];

    public function setUp(): void
    {
        parent::setUp();

        // without this Piwik::translate() hands back the bare key, so a test cannot tell a resolved
        // message from a missing one
        Fixture::loadAllTranslations();

        $this->originalGet = $_GET;
    }

    public function tearDown(): void
    {
        // these tests drive controller actions through $_GET, which outlives the test otherwise
        $_GET = $this->originalGet;

        Fixture::resetTranslations();

        parent::tearDown();
    }

    public function testSearchPluginsReturnsExactlyTheCardFieldAllowList()
    {
        $plugins = $this->searchPlugins();

        self::assertNotEmpty($plugins);

        // asserting the exact set, not just the absence of the heavy fields: a field added to the
        // Marketplace API or to the allow list has to be a deliberate change, since anything the
        // cards do not render is paid for by every visitor. See Controller::keepPluginCardFields().
        $always = [
            'canBeUpdated',
            'canTrialBeRequested',
            'categories',
            'consumer',
            'coverImage',
            'createdDateTime',
            'description',
            'displayName',
            'hasDownloadLink',
            'hasExceededLicense',
            'isActivated',
            'isDownloadable',
            'isEligibleForFreeTrial',
            'isFree',
            'isInstalled',
            'isInvalid',
            'isMissingLicense',
            'isNewBundle',
            'isPaid',
            'isTheme',
            'keywords',
            'lastUpdated',
            'lastUpdatedRaw',
            'licenseStatus',
            'missingRequirements',
            'name',
            'numDownloads',
            'numDownloadsPretty',
            'owner',
            'priceFrom',
            'promotions',
        ];
        $conditional = ['downloadNonce', 'isBundle', 'bundleSeats'];

        foreach ($plugins as $plugin) {
            $keys = array_keys($plugin);
            sort($keys);

            self::assertSame([], array_diff($keys, array_merge($always, $conditional)), sprintf(
                'unexpected field(s) in the plugin list for %s: %s',
                $plugin['name'] ?? '?',
                implode(', ', array_diff($keys, array_merge($always, $conditional)))
            ));
            self::assertSame([], array_diff($always, $keys), sprintf(
                'missing card field(s) for %s: %s',
                $plugin['name'] ?? '?',
                implode(', ', array_diff($always, $keys))
            ));
        }
    }

    public function testSearchPluginsShowsTheRequestsOfTheUserBeforeTheUpdate()
    {
        [$requested, $notRequested, $requestedEarlier] = array_column($this->searchPlugins(), 'name');

        // made by another user: until the history table exists, a pending request blocks every user
        Option::set('Marketplace.PluginTrialRequest.' . $requested, json_encode([
            'requestTime' => time(),
            'requestedBy' => 'bob',
        ]));

        // before the 6.1.0-rc2 update neither the decisions nor this user's requests can be read
        $preUpdateHistory = new class extends RequestHistory {
            /** @var string */
            public $requestedEarlier;

            public function getRequestsOfLogin(string $login): array
            {
                return [];
            }

            public function getLastDecisionId(): ?int
            {
                return null;
            }

            public function hasRequested(string $pluginName, string $login): ?bool
            {
                return null;
            }

            public function getRequestedPlugins(string $login): ?array
            {
                return [$this->requestedEarlier];
            }
        };
        $preUpdateHistory->requestedEarlier = $requestedEarlier;
        $container = StaticContainer::getContainer();
        $originalHistory = $container->get(RequestHistory::class);
        $originalAccess = $container->get(Access::class);
        $container->set(RequestHistory::class, $preUpdateHistory);
        FakeAccess::$superUser = false;
        FakeAccess::$identity = 'alice';
        FakeAccess::$idSitesView = [1];
        $container->set(Access::class, new FakeAccess());

        try {
            $_GET = ['module' => 'Marketplace', 'action' => 'searchPlugins', 'format' => 'JSON'];
            $cards = array_column(json_decode(StaticContainer::get(Controller::class)->searchPlugins(), true), null, 'name');
        } finally {
            $container->set(RequestHistory::class, $originalHistory);
            $container->set(Access::class, $originalAccess);
            FakeAccess::clearAccess();
        }

        self::assertSame('pending', $cards[$requested]['requestStatus']);
        self::assertSame(RequestHistory::REQUEST_TYPE_TRIAL, $cards[$requested]['requestType']);
        self::assertNull($cards[$notRequested]['requestStatus']);
        // its option is gone once decided, and a second request would be refused
        self::assertSame('pending', $cards[$requestedEarlier]['requestStatus']);
    }

    public function testSearchPluginsKeepsTheFieldsTheModalNeedsWhenItsOwnRequestFails()
    {
        // the modal renders the card row when getPluginDetails fails, and read a bundle as an
        // ordinary plugin while these were trimmed away
        $this->pluginsFixture = 'system_v2.0_plugins_sort-lastupdated.json';

        $sent = json_decode($this->service->getFixtureContent($this->pluginsFixture), true);
        $bundles = array_column(array_filter($sent['plugins'], static function (array $plugin) {
            return !empty($plugin['isBundle']);
        }), 'name');

        self::assertNotEmpty($bundles, 'the fixture no longer carries a bundle to check');

        $cards = array_column($this->searchPlugins(), null, 'name');

        foreach ($bundles as $name) {
            self::assertArrayHasKey($name, $cards);
            self::assertTrue($cards[$name]['isBundle'] ?? false, "$name reaches the modal as a plugin");
        }
    }

    public function testSearchPluginsCarriesTheSeatTierEachBundleIsSoldAt()
    {
        // these three bundles are one product per tier, and the list repeats that tier across a
        // product's variations - two billing periods in two currencies - so the label the card
        // shows must not depend on which of them addPriceFrom() picked
        $this->pluginsFixture = 'system_v2.0_plugins_sort-lastupdated.json';

        $cards = array_column($this->searchPlugins(), null, 'name');

        self::assertSame(4, $cards['TeamBundle']['bundleSeats'] ?? null);
        self::assertSame(20, $cards['BusinessBundle']['bundleSeats'] ?? null);
        self::assertSame(50, $cards['EnterpriseBundle']['bundleSeats'] ?? null);
    }

    public function testSearchPluginsCarriesTheCategorySlugsTheTabBarIsBuiltFrom()
    {
        // the tab bar, the section stack and the card chips are all derived from this one field,
        // client-side, so nothing else on the page can stand in for it
        $this->pluginsFixture = 'system_v2.0_plugins_sort-lastupdated.json';

        $cards = array_column($this->searchPlugins(), 'categories', 'name');

        self::assertNotEmpty($cards);
        self::assertSame(['security'], $cards['SecurityInfo'] ?? null);
        self::assertSame(['database'], $cards['CustomAlerts'] ?? null);
        // a plugin no category claims reaches the client as an empty list, never as a missing key
        self::assertSame([], $cards['WooCommerceAnalytics'] ?? null);

        $slugs = array_unique(array_merge(...array_values($cards)));
        sort($slugs);

        self::assertSame(
            ['customisation', 'database', 'development', 'insights', 'integration', 'security'],
            $slugs
        );
    }

    public function testSearchPluginsCarriesThePromotionPositionsTheHomeSectionsAreOrderedBy()
    {
        // the Featured and Best selling rows are built and ordered client-side from this field
        // alone; the position is the plugin's place in the list the Marketplace keeps
        $this->pluginsFixture = 'system_v2.0_plugins_sort-lastupdated.json';

        $cards = array_column($this->searchPlugins(), 'promotions', 'name');

        self::assertNotEmpty($cards);
        self::assertSame(['featured' => 0, 'bestselling' => 1], $cards['CustomReports'] ?? null);
        self::assertSame(['bestselling' => 4], $cards['UsersFlow'] ?? null);
        // a plugin in no list reaches the client as an empty map, never as a missing key
        self::assertSame([], $cards['WooCommerceAnalytics'] ?? null);
    }

    public function testGetPluginDetailsReturnsTheFieldsTheListOmits()
    {
        // the overview runs first in a browser, so the list the modal reads from is already cached
        $this->searchPlugins();

        $plugin = $this->getPluginDetails('TreemapVisualization');

        self::assertSame('TreemapVisualization', $plugin['name']);

        foreach (['versions', 'shop', 'screenshots', 'support', 'authors', 'changelog'] as $field) {
            self::assertArrayHasKey($field, $plugin, "the modal renders $field");
        }
    }

    public function testGetPluginDetailsReturnsTheLatestVersionOnly()
    {
        $this->searchPlugins();

        $plugin = $this->getPluginDetails('TreemapVisualization');

        // only the latest version is rendered and each version carries its own readme HTML, which
        // is what made the list response large in the first place
        self::assertCount(1, $plugin['versions']);
        self::assertSame($plugin['latestVersion'], $plugin['versions'][0]['name']);
    }

    public function testGetPluginDetailsAnswersAnUnknownPluginAsAJsonErrorRatherThanThrowing()
    {
        // module=Marketplace is not an API request, so throwing here would render the HTML error
        // page with a 500 and log a stack trace, and AjaxHelper would show its own literal instead
        // of this message. A result=error body is what carries the text to the modal.
        $response = $this->dispatch('getPluginDetails', ['pluginName' => 'NotOnTheMarketplace']);
        $decoded = json_decode($response, true);

        self::assertSame('error', $decoded['result']);
        self::assertNotEmpty($decoded['message']);
        self::assertStringContainsString('NotOnTheMarketplace', $decoded['message']);
    }

    public function testGetPluginDetailsAnswersAnUnreachableMarketplaceAsAJsonErrorRatherThanThrowing()
    {
        // the most likely way this action fails, since it runs every time a modal is opened. Left
        // to throw it would render the HTML error page with a 500 and log a stack trace at ERROR,
        // and AjaxHelper would show its own literal instead of a message naming the plugin.
        $this->service->throwException(new ServiceException('Marketplace could not be reached'));

        $response = $this->dispatch('getPluginDetails', ['pluginName' => 'TreemapVisualization']);
        $decoded = json_decode($response, true);

        self::assertSame('error', $decoded['result']);
        self::assertStringContainsString('TreemapVisualization', $decoded['message']);
    }

    /**
     * @return array<string, mixed>
     */
    private function getPluginDetails(string $pluginName): array
    {
        return json_decode($this->dispatch('getPluginDetails', ['pluginName' => $pluginName]), true);
    }

    public function testDownloadIsForbiddenWhenPluginsAdminIsDisabled()
    {
        Config::getInstance()->General['enable_plugins_admin'] = 0;
        $_GET = ['module' => 'Marketplace', 'action' => 'download', 'pluginName' => 'TreemapVisualization'];

        $this->expectException(NoPrivilegesException::class);
        $this->expectExceptionCode(403);

        $this->dispatchUntilRedirect('download');
    }

    public function testInstallRequestedPluginsIsForbiddenWhenPluginsAdminIsDisabled()
    {
        $this->requestPlugin('TreemapVisualization', 'alice');
        Config::getInstance()->General['enable_plugins_admin'] = 0;

        $this->expectException(NoPrivilegesException::class);
        $this->expectExceptionCode(403);

        $this->dispatchInstallRequested('TreemapVisualization');
    }

    public function testInstallRequestedPluginsIsForbiddenWhilePluginRequestsAreOff()
    {
        $this->requestPlugin('TreemapVisualization', 'alice');
        Config::getInstance()->General['plugin_trial_request_expiration_in_days'] = -1;

        $this->expectException(NoPrivilegesException::class);
        $this->expectExceptionCode(403);

        $this->dispatchInstallRequested('TreemapVisualization');
    }

    public function testInstallRequestedPluginsRejectsAnInvalidNonce()
    {
        $this->requestPlugin('TreemapVisualization', 'alice');

        try {
            $this->dispatchInstallRequested('TreemapVisualization', 'invalid');
            self::fail('The action accepted an invalid nonce');
        } catch (\Exception $e) {
            self::assertSame(Piwik::translate('General_ExceptionSecurityCheckFailed'), $e->getMessage());
        }

        self::assertFalse(PluginManager::getInstance()->isPluginActivated('TreemapVisualization'));
        self::assertCount(1, StaticContainer::get(RequestHistory::class)->getPendingRequests());
    }

    public function testInstallRequestedPluginsActivatesThePluginAndApprovesItsRequestsAsTheSuperUser()
    {
        $this->requestPlugin('TreemapVisualization', 'alice');
        $this->requestPlugin('TreemapVisualization', 'bob');

        $redirectUrl = $this->dispatchInstallRequested('TreemapVisualization');

        self::assertStringContainsString('action=manageRequests', $redirectUrl);
        self::assertStringNotContainsString('nonce=', $redirectUrl);
        self::assertTrue(PluginManager::getInstance()->isPluginActivated('TreemapVisualization'));
        self::assertSame([], $this->installedPlugins, 'A plugin already on disk is activated without downloading it');
        self::assertSame([], StaticContainer::get(RequestHistory::class)->getPendingRequests());

        $decisions = StaticContainer::get(RequestHistory::class)->getDecisions();
        self::assertCount(1, $decisions);
        self::assertSame(RequestHistory::DECISION_APPROVED, $decisions[0]['decision']);
        self::assertSame(Piwik::getCurrentUserLogin(), $decisions[0]['decided_by']);

        self::assertSame(['alice@example.org', 'bob@example.org'], $this->getDecisionEmailRecipients());
        self::assertSame(
            [Piwik::translate('Marketplace_RequestedPluginInstalled', ['Treemap Visualization', 2])],
            $this->getNotificationMessages()
        );
    }

    public function testInstallRequestedPluginsCountsOnlyTheEmailsThatWereSent()
    {
        $this->requestPlugin('TreemapVisualization', 'alice');
        Piwik::addAction('Mail.shouldSend', function (&$shouldSend) {
            $shouldSend = false;
        });

        $this->dispatchInstallRequested('TreemapVisualization');

        self::assertSame(
            [Piwik::translate('Marketplace_RequestedPluginInstalled', ['Treemap Visualization', 0])],
            $this->getNotificationMessages()
        );
    }

    public function testInstallRequestedPluginsKeepsTheRequestsPendingWhenThePluginCannotBeActivated()
    {
        // the mocked installer downloads nothing, so activating the plugin fails as a broken download would
        $this->requestPlugin('Barometer', 'alice');

        $this->dispatchInstallRequested('Barometer');

        self::assertSame(['Barometer'], $this->installedPlugins);
        self::assertCount(1, StaticContainer::get(RequestHistory::class)->getPendingRequests());
        self::assertSame([], StaticContainer::get(RequestHistory::class)->getDecisions());
        self::assertSame([], $this->getDecisionEmailRecipients());
        self::assertSame(
            [Piwik::translate('Marketplace_RequestedPluginActivationFailed', ['Barometer', 'The plugin Barometer was not found.'])],
            $this->getNotificationMessages()
        );
    }

    public function testInstallRequestedPluginsDoesNotActivateAPluginDeclinedWhileItWasLookedUp()
    {
        $this->requestPlugin('TreemapVisualization', 'alice');
        $this->onPluginInfoRequest = function (string $pluginName) {
            StaticContainer::get(PluginTrialService::class)->decide($pluginName, RequestHistory::DECISION_DECLINED);
        };

        $this->dispatchInstallRequested('TreemapVisualization');

        self::assertFalse(PluginManager::getInstance()->isPluginActivated('TreemapVisualization'));
        $decisions = StaticContainer::get(RequestHistory::class)->getDecisions();
        self::assertSame([RequestHistory::DECISION_DECLINED], array_column($decisions, 'decision'));
        self::assertSame(
            [Piwik::translate('Marketplace_NoPendingRequestsForPlugin', 'Treemap Visualization')],
            $this->getNotificationMessages()
        );
    }

    public function testInstallRequestedPluginsReportsAPluginDeclinedWhileItWasActivated()
    {
        $this->requestPlugin('TreemapVisualization', 'alice');
        Piwik::addAction('PluginManager.pluginActivated', function (string $pluginName) {
            StaticContainer::get(PluginTrialService::class)->decide($pluginName, RequestHistory::DECISION_DECLINED);
        });

        $this->dispatchInstallRequested('TreemapVisualization');

        $decisions = StaticContainer::get(RequestHistory::class)->getDecisions();
        self::assertSame([RequestHistory::DECISION_DECLINED], array_column($decisions, 'decision'));
        $notifications = array_values(NotificationManager::getAllNotificationsToDisplay());
        self::assertSame(
            [Piwik::translate('Marketplace_RequestedPluginActivatedAlreadyDecided', 'Treemap Visualization')],
            array_column($notifications, 'message')
        );
        self::assertSame(Notification::CONTEXT_WARNING, $notifications[0]->context);
    }

    public function testInstallRequestedPluginsRefusesAPluginWhoseRequirementsAreNotMet()
    {
        $this->requestPlugin('Barometer', 'alice');
        $info = json_decode($this->service->getFixtureContent('v2.0_plugins_Barometer_info.json'), true);
        foreach ($info['versions'] as &$version) {
            $version['requires'] = ['matomo' => '>=99.0.0'];
        }
        unset($version);
        $this->pluginInfoAnswers['Barometer'] = $info;

        $this->dispatchInstallRequested('Barometer');

        self::assertSame([], $this->installedPlugins);
        self::assertCount(1, StaticContainer::get(RequestHistory::class)->getPendingRequests());
        self::assertSame(
            [Piwik::translate('Marketplace_RequestedPluginCannotBeInstalled', 'Barometer')],
            $this->getNotificationMessages()
        );
    }

    public function testInstallRequestedPluginsReportsAFailureThatHitsEveryPluginOnce()
    {
        $this->requestPlugin('TreemapVisualization', 'alice');
        $this->requestPlugin('Barometer', 'alice');
        $outage = new ServiceException('The Marketplace is unavailable', ServiceException::HTTP_ERROR);
        $this->pluginInfoAnswers['TreemapVisualization'] = $outage;
        $this->pluginInfoAnswers['Barometer'] = $outage;

        $this->dispatchInstallRequested(null);

        self::assertSame(['The Marketplace is unavailable'], $this->getNotificationMessages());
        self::assertCount(2, StaticContainer::get(RequestHistory::class)->getPendingRequests());
    }

    public function testInstallRequestedPluginsReportsAnInstallerErrorForEachPluginItHits()
    {
        $info = json_decode($this->service->getFixtureContent('v2.0_plugins_Barometer_info.json'), true);
        $info['name'] = 'SecondBarometer';
        $info['displayName'] = 'Data';
        $this->pluginInfoAnswers['SecondBarometer'] = $info;
        $this->requestPlugin('Barometer', 'alice');
        $this->requestPlugin('SecondBarometer', 'alice');
        $this->installFailure = new \Exception('Could not create a required data directory.');

        $this->dispatchInstallRequested(null);

        self::assertSame(['Barometer', 'SecondBarometer'], $this->installedPlugins);
        self::assertSame(
            [
                [Piwik::translate('Marketplace_RequestedPluginInstallFailed', ['Barometer', 'Could not create a required data directory.']), false],
                [Piwik::translate('Marketplace_RequestedPluginInstallFailed', ['Data', 'Could not create a required data directory.']), false],
            ],
            $this->getNotificationMessagesAndRawFlags()
        );
    }

    public function testInstallRequestedPluginsEscapesTheDisplayNameInAnHtmlFailureNotice()
    {
        $info = json_decode($this->service->getFixtureContent('v2.0_plugins_Barometer_info.json'), true);
        $info['displayName'] = '<b>Gauge</b>';
        $this->requestPlugin('Barometer', 'alice');
        $this->pluginInfoAnswers['Barometer'] = $info;
        $this->installFailure = new \Piwik\Exception\Exception('Disk <em>full</em>');
        $this->installFailure->setIsHtmlMessage();

        $this->dispatchInstallRequested('Barometer');

        self::assertSame(
            [[Piwik::translate('Marketplace_RequestedPluginInstallFailed', ['&lt;b&gt;Gauge&lt;/b&gt;', 'Disk <em>full</em>']), true]],
            $this->getNotificationMessagesAndRawFlags()
        );
    }

    public function testInstallRequestedPluginsLeavesMarkupInAPlainFailureNoticeToBeEscapedOnDisplay()
    {
        $info = json_decode($this->service->getFixtureContent('v2.0_plugins_Barometer_info.json'), true);
        $info['displayName'] = '<b>Gauge</b>';
        $this->requestPlugin('Barometer', 'alice');
        $this->pluginInfoAnswers['Barometer'] = $info;
        $this->installFailure = new \Exception('Disk <em>full</em>');

        $this->dispatchInstallRequested('Barometer');

        self::assertSame(
            [[Piwik::translate('Marketplace_RequestedPluginInstallFailed', ['<b>Gauge</b>', 'Disk <em>full</em>']), false]],
            $this->getNotificationMessagesAndRawFlags()
        );
    }

    public function testInstallRequestedPluginsReportsAFailureAfterActivationAsAnActivationFailure()
    {
        $this->requestPlugin('TreemapVisualization', 'alice');
        Piwik::addAction('PluginManager.pluginActivated', function () {
            throw new \Exception('An observer failed');
        });

        $this->dispatchInstallRequested('TreemapVisualization');

        self::assertTrue(PluginManager::getInstance()->isPluginActivated('TreemapVisualization'));
        self::assertSame(
            [[Piwik::translate('Marketplace_RequestedPluginActivationFailed', ['Treemap Visualization', 'An observer failed']), false]],
            $this->getNotificationMessagesAndRawFlags()
        );
    }

    public function testInstallRequestedPluginsLeavesTheDownloadNoticeUnprefixed()
    {
        $this->requestPlugin('Barometer', 'alice');
        $this->installFailure = new \Exception('PCLZIP_ERR_BAD_FORMAT (-10) : Unable to find End of Central Dir Record signature');

        $this->dispatchInstallRequested('Barometer');

        $messages = $this->getNotificationMessages();
        self::assertCount(1, $messages);
        self::assertStringStartsWith('The Barometer plugin could not be installed', $messages[0]);
    }

    public function testInstallRequestedPluginsRejectsAnInvalidPluginName()
    {
        $this->requestPlugin('TreemapVisualization', 'alice');

        $this->expectException(BadRequestException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('Invalid plugin name given');

        $this->dispatchInstallRequested('a-b');
    }

    public function testInstallAllRequestedPluginsSkipsAPluginTheMarketplaceDoesNotOfferWithoutReportingIt()
    {
        $this->requestPlugin('TreemapVisualization', 'alice');
        $this->requestPlugin('Barometer', 'alice');
        $unknown = new ServiceException('Requested plugin does not exist.', ServiceException::API_ERROR);
        $this->pluginInfoAnswers['TreemapVisualization'] = $unknown;
        $this->pluginInfoAnswers['Barometer'] = $unknown;

        $this->dispatchInstallRequested(null);

        self::assertSame([], $this->getNotificationMessages());
        self::assertCount(2, StaticContainer::get(RequestHistory::class)->getPendingRequests());
    }

    public function testInstallRequestedPluginsReportsThatTheMarketplaceDoesNotOfferTheChosenPlugin()
    {
        $this->requestPlugin('Barometer', 'alice');
        $this->pluginInfoAnswers['Barometer'] = new ServiceException(
            'Requested plugin does not exist.',
            ServiceException::API_ERROR
        );

        $this->dispatchInstallRequested('Barometer');

        self::assertCount(1, $this->getNotificationMessages());
    }

    public function testInstallRequestedPluginsReportsAPhpErrorAndCarriesOnWithTheNextPlugin()
    {
        $info = json_decode($this->service->getFixtureContent('v2.0_plugins_Barometer_info.json'), true);
        $info['name'] = 'SecondBarometer';
        $this->pluginInfoAnswers['SecondBarometer'] = $info;
        $this->requestPlugin('Barometer', 'alice');
        $this->requestPlugin('SecondBarometer', 'alice');
        $this->installFailure = new \Error('Call to undefined function');

        $this->dispatchInstallRequested(null);

        self::assertSame(['Barometer', 'SecondBarometer'], $this->installedPlugins);
        self::assertCount(2, $this->getNotificationMessages());
    }

    public function testInstallAllRequestedPluginsActivatesAPluginAfterTheRequestedPluginItRequires()
    {
        // ExampleAPI comes first, so it is looked at before the plugin it requires is active
        $this->requestPluginRequiring('ExampleAPI', ['ExampleReport' => '>=0.1.0']);
        $this->requestPluginRequiring('ExampleReport', []);

        $this->dispatchInstallRequested(null);

        self::assertSame([], $this->installedPlugins);
        self::assertTrue(PluginManager::getInstance()->isPluginActivated('ExampleReport'));
        self::assertTrue(PluginManager::getInstance()->isPluginActivated('ExampleAPI'));
        self::assertSame([], StaticContainer::get(RequestHistory::class)->getPendingRequests());
        self::assertCount(2, $this->getNotificationMessages());
    }

    public function testInstallAllRequestedPluginsReportsAPluginWhoseRequiredPluginIsNotRequested()
    {
        $this->requestPluginRequiring('ExampleAPI', ['ExampleReport' => '>=0.1.0']);
        if (PluginManager::getInstance()->isPluginActivated('ExampleReport')) {
            PluginManager::getInstance()->deactivatePlugin('ExampleReport');
        }

        $this->dispatchInstallRequested(null);

        self::assertFalse(PluginManager::getInstance()->isPluginActivated('ExampleAPI'));
        self::assertSame(
            [Piwik::translate('Marketplace_RequestedPluginCannotBeInstalled', 'ExampleAPI')],
            $this->getNotificationMessages()
        );
    }

    public function testInstallRequestedPluginsIsForbiddenForAUserWithoutSuperUserAccess()
    {
        $this->requestPlugin('TreemapVisualization', 'alice');
        $_GET = [
            'module' => 'Marketplace',
            'action' => 'installRequestedPlugins',
            'pluginName' => 'TreemapVisualization',
        ];
        Access::getInstance()->setSuperUserAccess(false);

        try {
            // called directly: the front controller answers the exception with the login page
            StaticContainer::get(Controller::class)->installRequestedPlugins();
            self::fail('A user without super user access reached the action');
        } catch (NoAccessException $e) {
            self::assertFalse(PluginManager::getInstance()->isPluginActivated('TreemapVisualization'));
        }
    }

    public function testInstallRequestedPluginsRefusesAPaidPlugin()
    {
        $this->pluginInfoAnswers['PaidPlugin1'] = 'v2.0_plugins_PaidPlugin1_info.json';
        $this->requestPlugin('PaidPlugin1', 'alice');

        $this->dispatchInstallRequested('PaidPlugin1');

        self::assertSame([], $this->installedPlugins);
        self::assertCount(1, StaticContainer::get(RequestHistory::class)->getPendingRequests());
        self::assertSame(
            [Piwik::translate('Marketplace_RequestedPluginCannotBeInstalled', 'Paid Plugin 1')],
            $this->getNotificationMessages()
        );
    }

    public function testInstallRequestedPluginsInstallsNothingForAPluginWithNoPendingRequest()
    {
        $this->requestPlugin('Barometer', 'alice');

        $this->dispatchInstallRequested('PaidPlugin1');

        self::assertSame([], $this->installedPlugins);
        self::assertCount(1, StaticContainer::get(RequestHistory::class)->getPendingRequests());
        self::assertSame(
            [Piwik::translate('Marketplace_NoPendingRequestsForPlugin', 'PaidPlugin1')],
            $this->getNotificationMessages()
        );
    }

    public function testInstallAllRequestedPluginsSkipsPaidPluginsAndApprovesOnlyThoseThatEndUpActive()
    {
        $this->pluginInfoAnswers['PaidPlugin1'] = 'v2.0_plugins_PaidPlugin1_info.json';
        $this->requestPlugin('TreemapVisualization', 'alice');
        $this->requestPlugin('Barometer', 'alice');
        $this->requestPlugin('PaidPlugin1', 'bob');

        $this->dispatchInstallRequested(null);

        self::assertSame(['Barometer'], $this->installedPlugins);
        self::assertTrue(PluginManager::getInstance()->isPluginActivated('TreemapVisualization'));

        $pending = array_column(StaticContainer::get(RequestHistory::class)->getPendingRequests(), 'plugin_name');
        sort($pending);
        self::assertSame(['Barometer', 'PaidPlugin1'], $pending);
        self::assertSame(['alice@example.org'], $this->getDecisionEmailRecipients());

        $messages = $this->getNotificationMessages();
        self::assertCount(2, $messages, 'One success and one failure, and nothing about the skipped paid plugin');
        self::assertContains(
            Piwik::translate('Marketplace_RequestedPluginInstalledOneUserNotified', ['Treemap Visualization', 1]),
            $messages
        );
    }

    private function requestPlugin(string $pluginName, string $login): void
    {
        // active in the test environment, where a request for it could never be pending
        if (PluginManager::getInstance()->isPluginActivated($pluginName)) {
            PluginManager::getInstance()->deactivatePlugin($pluginName);
        }

        if (!(new UsersModel())->userExists($login)) {
            (new UsersModel())->addUser($login, 'password', $login . '@example.org', Date::now()->getDatetime());
        }

        $this->pluginInfoAnswers['TreemapVisualization'] = 'v2.0_plugins_TreemapVisualization_info.json';
        $this->pluginInfoAnswers['Barometer'] = 'v2.0_plugins_Barometer_info.json';

        StaticContainer::get(RequestHistory::class)
            ->add($pluginName, $login, time(), RequestHistory::REQUEST_TYPE_INSTALL);
    }

    /**
     * Requests a free plugin that is on disk, answering its info request with the given requirements
     *
     * @param array<string, string> $requires
     */
    private function requestPluginRequiring(string $pluginName, array $requires): void
    {
        $info = json_decode($this->service->getFixtureContent('v2.0_plugins_Barometer_info.json'), true);
        $info['name'] = $pluginName;
        $info['displayName'] = $pluginName;
        foreach ($info['versions'] as &$version) {
            $version['requires'] = $requires;
        }
        unset($version);

        $this->requestPlugin($pluginName, 'alice');
        $this->pluginInfoAnswers[$pluginName] = $info;
    }

    /**
     * @return string the URL the action redirects to
     */
    private function dispatchInstallRequested(?string $pluginName, ?string $nonce = null): string
    {
        $this->createWebsiteForAdminPages();

        $_GET = [
            'module' => 'Marketplace',
            'action' => 'installRequestedPlugins',
            'nonce' => $nonce ?? Nonce::getNonce(Controller::INSTALL_REQUESTED_NONCE),
        ];
        if ($pluginName !== null) {
            $_GET['pluginName'] = $pluginName;
        }

        $this->decisionEmails = [];
        Piwik::addAction('Mail.send', function (Mail $mail) {
            if ($mail instanceof PluginRequestDecidedEmail) {
                $this->decisionEmails[] = $mail;
            }
        });

        return $this->dispatchUntilRedirect('installRequestedPlugins');
    }

    /**
     * @return string[]
     */
    private function getDecisionEmailRecipients(): array
    {
        $recipients = [];
        foreach ($this->decisionEmails as $email) {
            $recipients = array_merge($recipients, array_keys($email->getRecipients()));
        }
        sort($recipients);

        return $recipients;
    }

    public function testUpdatePluginUpdatesTheRemainingPluginsWhenAnInfoRequestFails()
    {
        // a plugin the license key no longer covers is answered with an error on its info request,
        // which is raised before the plugin is downloaded and used to end the whole run there
        $this->pluginInfoAnswers = [
            'SecurityInfo' => new ServiceException('Requested plugin does not exist.', ServiceException::API_ERROR),
            'TreemapVisualization' => 'v2.0_plugins_TreemapVisualization_info.json',
        ];

        $response = $this->dispatchUpdate('SecurityInfo,TreemapVisualization');

        self::assertSame(['TreemapVisualization'], $this->installedPlugins);
        self::assertStringContainsString('Requested plugin does not exist.', $response);
        self::assertStringContainsString(
            Piwik::translate('Marketplace_PluginsCouldNotBeUpdated', 'SecurityInfo'),
            $response
        );
    }

    public function testUpdatePluginNotifiesOnlyOnceAboutAFailureThatHitsEveryPlugin()
    {
        // a Marketplace or network error is answered to every info request alike, and a persistent
        // notification per selected plugin would only repeat the same message
        $unreachable = new ServiceException('Marketplace could not be reached', ServiceException::HTTP_ERROR);

        $this->pluginInfoAnswers = [
            'SecurityInfo' => $unreachable,
            'Provider' => $unreachable,
            'TreemapVisualization' => 'v2.0_plugins_TreemapVisualization_info.json',
        ];

        $response = $this->dispatchUpdate('SecurityInfo,Provider,TreemapVisualization');

        self::assertSame(['TreemapVisualization'], $this->installedPlugins);
        self::assertSame(1, substr_count($response, 'Marketplace could not be reached'));

        // both are still named as not updated, only the error itself is not repeated
        self::assertStringContainsString(
            Piwik::translate('Marketplace_PluginsCouldNotBeUpdated', 'SecurityInfo, Provider'),
            $response
        );
    }

    public function testUpdatePluginKeepsTheFailureSummaryWhenAPageInBetweenDropsTransientNotifications()
    {
        $this->pluginInfoAnswers = [
            'SecurityInfo' => new ServiceException('Requested plugin does not exist.', ServiceException::API_ERROR),
            'TreemapVisualization' => 'v2.0_plugins_TreemapVisualization_info.json',
        ];

        $redirectUrl = $this->dispatchUpdateUntilRedirect('SecurityInfo,TreemapVisualization');

        // what the "Database upgrade required" screen does when an updated plugin ships a migration
        NotificationManager::cancelAllNonPersistent();

        self::assertStringContainsString(
            Piwik::translate('Marketplace_PluginsCouldNotBeUpdated', 'SecurityInfo'),
            $this->followRedirect($redirectUrl)
        );
    }

    public function testUpdatePluginResultShowsTheFailureSummaryOnlyOnce()
    {
        $this->pluginInfoAnswers = [
            'SecurityInfo' => new ServiceException('Requested plugin does not exist.', ServiceException::API_ERROR),
            'TreemapVisualization' => 'v2.0_plugins_TreemapVisualization_info.json',
        ];

        $failureSummary = Piwik::translate('Marketplace_PluginsCouldNotBeUpdated', 'SecurityInfo');

        self::assertStringContainsString($failureSummary, $this->dispatchUpdate('SecurityInfo,TreemapVisualization'));
        self::assertNotContains($failureSummary, $this->getNotificationMessages());
    }

    public function testUpdatePluginDropsTheFailureSummaryOfAnEarlierUpdate()
    {
        $this->pluginInfoAnswers = [
            'SecurityInfo' => new ServiceException('Requested plugin does not exist.', ServiceException::API_ERROR),
            'TreemapVisualization' => 'v2.0_plugins_TreemapVisualization_info.json',
        ];

        // the result page is skipped, as it is when an updated plugin ships a migration
        $this->dispatchUpdateUntilRedirect('SecurityInfo,TreemapVisualization');

        // a later update where every plugin fails returns before posting a summary of its own
        $this->dispatchUpdateUntilRedirect('SecurityInfo');

        self::assertNotContains(
            Piwik::translate('Marketplace_PluginsCouldNotBeUpdated', 'SecurityInfo'),
            $this->getNotificationMessages()
        );
    }

    public function testUpdatePluginReplacesTheSuccessSummaryOfAnEarlierUpdate()
    {
        $this->pluginInfoAnswers = [
            'TreemapVisualization' => 'v2.0_plugins_TreemapVisualization_info.json',
        ];

        // the result page is skipped both times, as it is when an updated plugin ships a migration
        $this->dispatchUpdateUntilRedirect('TreemapVisualization');
        $this->dispatchUpdateUntilRedirect('TreemapVisualization');

        $installedVersion = (new MetadataLoader('TreemapVisualization'))->load()['version'];
        $successMessage = Piwik::translate('Marketplace_StepPluginSuccessfullyUpdated', ['TreemapVisualization', $installedVersion]);
        self::assertSame(1, count(array_keys($this->getNotificationMessages(), $successMessage, true)));
    }

    public function testUpdatePluginRedirectsToTheResultPageInsteadOfRenderingIt()
    {
        $this->pluginInfoAnswers = [
            'TreemapVisualization' => 'v2.0_plugins_TreemapVisualization_info.json',
        ];

        $redirectUrl = $this->dispatchUpdateUntilRedirect('TreemapVisualization');
        parse_str((string) parse_url($redirectUrl, PHP_URL_QUERY), $query);

        self::assertSame('updatePluginResult', $query['action']);
        self::assertArrayNotHasKey('nonce', $query);
        self::assertArrayNotHasKey('pluginName', $query);
        self::assertSame(
            ['plugins' => ['TreemapVisualization'], 'marketplaceUrl' => ''],
            PluginInstallResults::get($query[PluginInstallResults::TOKEN_PARAMETER])
        );
    }

    public function testUpdatePluginResultShowsTheVersionInstalledOnDisk()
    {
        $this->pluginInfoAnswers = [
            'TreemapVisualization' => 'v2.0_plugins_TreemapVisualization_info.json',
        ];

        $response = $this->dispatchUpdate('TreemapVisualization');

        $installedVersion = (new MetadataLoader('TreemapVisualization'))->load()['version'];
        self::assertStringContainsString(
            Piwik::translate('Marketplace_StepPluginSuccessfullyUpdated', ['TreemapVisualization', $installedVersion]),
            $response
        );
    }

    public function testUpdatePluginLeavesASuccessSummaryForWhenTheResultPageIsNeverShown()
    {
        $this->pluginInfoAnswers = [
            'TreemapVisualization' => 'v2.0_plugins_TreemapVisualization_info.json',
        ];

        $this->dispatchUpdateUntilRedirect('TreemapVisualization');

        // the "Database upgrade required" screen drops these, then continues to the dashboard
        NotificationManager::cancelAllNonPersistent();

        $installedVersion = (new MetadataLoader('TreemapVisualization'))->load()['version'];
        self::assertContains(
            Piwik::translate('Marketplace_StepPluginSuccessfullyUpdated', ['TreemapVisualization', $installedVersion]),
            $this->getNotificationMessages()
        );
    }

    public function testUpdatePluginResultWithdrawsTheSuccessSummaryItShowsItself()
    {
        $this->pluginInfoAnswers = [
            'TreemapVisualization' => 'v2.0_plugins_TreemapVisualization_info.json',
        ];

        $response = $this->followRedirect($this->dispatchUpdateUntilRedirect('TreemapVisualization'));

        $installedVersion = (new MetadataLoader('TreemapVisualization'))->load()['version'];
        $successMessage = Piwik::translate('Marketplace_StepPluginSuccessfullyUpdated', ['TreemapVisualization', $installedVersion]);
        self::assertSame(1, substr_count($response, $successMessage));
        self::assertNotContains($successMessage, $this->getNotificationMessages());
    }

    /**
     * @return string[]
     */
    private function getNotificationMessages(): array
    {
        return array_values(array_map(static function ($notification) {
            return $notification->message;
        }, NotificationManager::getAllNotificationsToDisplay()));
    }

    /**
     * @return list<array{string, bool}>
     */
    private function getNotificationMessagesAndRawFlags(): array
    {
        return array_values(array_map(static function ($notification) {
            return [$notification->message, $notification->raw];
        }, NotificationManager::getAllNotificationsToDisplay()));
    }

    public function testUpdatePluginResultRedirectsToTheMarketplaceForAnUnknownToken()
    {
        $_GET = [
            'module' => 'Marketplace',
            'action' => 'updatePluginResult',
            PluginInstallResults::TOKEN_PARAMETER => 'unknownToken',
        ];

        $redirectUrl = $this->dispatchUntilRedirect('updatePluginResult');

        self::assertStringContainsString('module=Marketplace&action=overview', $redirectUrl);
    }

    public function testInstallPluginResultLinksBackToTheMarketplacePageTheInstallStartedFrom()
    {
        $this->createWebsiteForAdminPages();

        $this->pluginInfoAnswers = [
            'TreemapVisualization' => 'v2.0_plugins_TreemapVisualization_info.json',
        ];

        $marketplaceUrl = Url::getCurrentUrlWithoutQueryString() . '?module=Marketplace&action=overview#?pluginType=plugins';
        $_GET = [
            'module' => 'Marketplace',
            'action' => 'installPlugin',
            'pluginName' => 'TreemapVisualization',
            'nonce' => Nonce::getNonce(Controller::INSTALL_NONCE),
            'referrer' => $marketplaceUrl,
        ];

        $response = $this->followRedirect($this->dispatchUntilRedirect('installPlugin'));

        self::assertSame(['TreemapVisualization'], $this->installedPlugins);
        self::assertStringContainsString(htmlspecialchars($marketplaceUrl, ENT_QUOTES), $response);
    }

    private function dispatchUpdate(string $pluginName): string
    {
        return $this->followRedirect($this->dispatchUpdateUntilRedirect($pluginName));
    }

    private function dispatchUpdateUntilRedirect(string $pluginName): string
    {
        $this->createWebsiteForAdminPages();

        $_GET = [
            'module' => 'Marketplace',
            'action' => 'updatePlugin',
            'pluginName' => $pluginName,
            'nonce' => Nonce::getNonce(Controller::UPDATE_NONCE),
        ];

        return $this->dispatchUntilRedirect('updatePlugin');
    }

    /**
     * @return string the URL the action redirects to
     */
    private function dispatchUntilRedirect(string $action): string
    {
        // a redirect is raised as an exception on the CLI, which leaves fetchDispatch()'s output buffer open
        $outputBufferLevel = ob_get_level();

        try {
            Access::doAsSuperUser(function () use ($action) {
                FrontController::getInstance()->fetchDispatch('Marketplace', $action);
            });
        } catch (\Exception $e) {
            if (!preg_match('/would redirect you to this URL: (\S+)/', $e->getMessage(), $matches)) {
                throw $e;
            }

            return $matches[1];
        } finally {
            while (ob_get_level() > $outputBufferLevel) {
                ob_end_clean();
            }
        }

        self::fail(sprintf('The "%s" action did not redirect', $action));
    }

    /**
     * Dispatches the result page a redirect points at, as the browser's next request would.
     */
    private function followRedirect(string $redirectUrl): string
    {
        parse_str((string) parse_url($redirectUrl, PHP_URL_QUERY), $query);
        $_GET = $query;

        return Access::doAsSuperUser(function () use ($query) {
            return FrontController::getInstance()->fetchDispatch($query['module'], $query['action']);
        });
    }

    private function createWebsiteForAdminPages(): void
    {
        // the result pages render a full admin page, whose menu resolves a site
        if (!Fixture::siteCreated(1)) {
            Fixture::createWebsite('2012-01-01 00:00:00');
        }
    }

    public function testSubscriptionOverviewClearsTheInvalidLicensesCache()
    {
        // this action renders a full admin page, whose menu resolves a site
        if (!Fixture::siteCreated(1)) {
            Fixture::createWebsite('2012-01-01 00:00:00');
        }

        // a license key is what makes the page fetch the consumer and render its license banners
        (new LicenseKey())->set('consumer2_paid1');

        $stale = ['exceeded' => ['FooPlugin'], 'expired' => [], 'noLicense' => []];

        Cache::getEagerCache()->save($this->invalidLicensesCacheKey, $stale);

        $this->dispatch('subscriptionOverview');

        // the page reads the licenses again while rendering its own banners, so the entry is
        // repopulated rather than absent - what matters is that the stale value did not survive
        self::assertNotSame($stale, Cache::getEagerCache()->fetch($this->invalidLicensesCacheKey));
    }

    public function testUnsubscribeTrialRequestEmailsAsksForConfirmationWithoutChangingTheSetting()
    {
        Fixture::createSuperUser();

        $html = $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $this->unsubscribeToken(Fixture::ADMIN_USER_LOGIN));

        self::assertStringContainsString('Are you sure you want to unsubscribe from plugin request email notifications?', $html);
        self::assertStringContainsString('name="confirm"', $html);
        self::assertNull($this->getNotifySetting(Fixture::ADMIN_USER_LOGIN));
    }

    public function testUnsubscribeTrialRequestEmailsSaysSoWhenTheLinkIsOpenedAgainAfterConfirming()
    {
        Fixture::createSuperUser();
        $token = $this->unsubscribeToken(Fixture::ADMIN_USER_LOGIN);
        $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $token, true);

        $html = $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $token);

        self::assertStringContainsString('You have been successfully unsubscribed from plugin request email notifications.', $html);
        self::assertStringNotContainsString('name="confirm"', $html);
    }

    public function testUnsubscribeTrialRequestEmailsRejectsATokenForAnotherLogin()
    {
        Fixture::createSuperUser();
        (new UsersModel())->addUser('someoneElse', 'password', 'else@example.org', Date::now()->getDatetime());

        $html = $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $this->unsubscribeToken('someoneElse'), true);

        self::assertStringContainsString('This unsubscribe link is not valid.', $html);
        self::assertNull($this->getNotifySetting(Fixture::ADMIN_USER_LOGIN));
    }

    public function testUnsubscribeTrialRequestEmailsRejectsTheLinkOnceTheUserIsDeleted()
    {
        $model = new UsersModel();
        $model->addUser('deletedUser', 'password', 'deleted@example.org', Date::now()->getDatetime());
        $token = $this->unsubscribeToken('deletedUser');
        $model->deleteUserOnly('deletedUser');

        $html = $this->dispatchUnsubscribe('deletedUser', $token);

        self::assertStringContainsString('This unsubscribe link is not valid.', $html);
    }

    public function testUnsubscribeTrialRequestEmailsTurnsTheEmailsOffForThatUserOnConfirm()
    {
        Fixture::createSuperUser();
        (new UsersModel())->addUser('otherUser', 'password', 'other@example.org', Date::now()->getDatetime());

        $html = $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $this->unsubscribeToken(Fixture::ADMIN_USER_LOGIN), true);

        self::assertStringContainsString('You have been successfully unsubscribed from plugin request email notifications.', $html);
        self::assertFalse((bool) $this->getNotifySetting(Fixture::ADMIN_USER_LOGIN));
        self::assertNull($this->getNotifySetting('otherUser'));
    }

    public function testUnsubscribeTrialRequestEmailsPostsTheEventOnlyWhenItTurnsTheEmailsOff()
    {
        Fixture::createSuperUser();
        $token = $this->unsubscribeToken(Fixture::ADMIN_USER_LOGIN);

        $postedFor = [];
        Piwik::addAction('Marketplace.trialRequestEmailsUnsubscribed', function (string $login) use (&$postedFor) {
            $postedFor[] = $login;
        });

        $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $token);
        self::assertSame([], $postedFor);

        $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $token, true);
        self::assertSame([Fixture::ADMIN_USER_LOGIN], $postedFor);

        // eg the link in an older email, once the emails are already off
        $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $token, true);
        self::assertSame([Fixture::ADMIN_USER_LOGIN], $postedFor);
    }

    public function testUnsubscribeTrialRequestEmailsRejectsAConfirmWithAnInvalidNonce()
    {
        Fixture::createSuperUser();

        $html = $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $this->unsubscribeToken(Fixture::ADMIN_USER_LOGIN), true, 'invalid');

        self::assertStringContainsString(Piwik::translate('Login_InvalidNonceToken'), $html);
        $this->assertFormOffersTheCurrentNonce($html);
        self::assertNull($this->getNotifySetting(Fixture::ADMIN_USER_LOGIN));
    }

    public function testUnsubscribeTrialRequestEmailsKeepsTheOpenFormValidAfterAConfirmWithoutANonce()
    {
        Fixture::createSuperUser();
        $token = $this->unsubscribeToken(Fixture::ADMIN_USER_LOGIN);
        $nonce = Nonce::getNonce(Controller::UNSUBSCRIBE_TRIAL_REQUEST_EMAILS_NONCE);

        $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $token, true, '');
        $html = $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $token, true, $nonce);

        self::assertStringContainsString('You have been successfully unsubscribed from plugin request email notifications.', $html);
    }

    public function testUnsubscribeTrialRequestEmailsOffersTheFormAgainAfterAFailedReferrerCheck()
    {
        Fixture::createSuperUser();
        $_SERVER['HTTP_REFERER'] = 'https://attacker.example.org/';

        try {
            $html = $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $this->unsubscribeToken(Fixture::ADMIN_USER_LOGIN), true);
        } finally {
            unset($_SERVER['HTTP_REFERER']);
        }

        self::assertStringContainsString('The form security failed because of an invalid "Referer" header.', $html);
        $this->assertFormOffersTheCurrentNonce($html);
        self::assertNull($this->getNotifySetting(Fixture::ADMIN_USER_LOGIN));
    }

    public function testUnsubscribeTrialRequestEmailsShowsSuccessForAnAlreadyUnsubscribedUserDespiteAFailedReferrerCheck()
    {
        Fixture::createSuperUser();
        $token = $this->unsubscribeToken(Fixture::ADMIN_USER_LOGIN);
        $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $token, true);
        $_SERVER['HTTP_REFERER'] = 'https://attacker.example.org/';

        try {
            $html = $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $token, true);
        } finally {
            unset($_SERVER['HTTP_REFERER']);
        }

        self::assertStringContainsString('You have been successfully unsubscribed from plugin request email notifications.', $html);
        self::assertStringNotContainsString('name="confirm"', $html);
    }

    public function testUnsubscribeTrialRequestEmailsShowsSuccessForAResubmittedConfirm()
    {
        Fixture::createSuperUser();
        $token = $this->unsubscribeToken(Fixture::ADMIN_USER_LOGIN);
        $nonce = Nonce::getNonce(Controller::UNSUBSCRIBE_TRIAL_REQUEST_EMAILS_NONCE);

        $postedFor = [];
        Piwik::addAction('Marketplace.trialRequestEmailsUnsubscribed', function (string $login) use (&$postedFor) {
            $postedFor[] = $login;
        });

        $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $token, true, $nonce);
        $html = $this->dispatchUnsubscribe(Fixture::ADMIN_USER_LOGIN, $token, true, $nonce);

        self::assertStringContainsString('You have been successfully unsubscribed from plugin request email notifications.', $html);
        self::assertFalse((bool) $this->getNotifySetting(Fixture::ADMIN_USER_LOGIN));
        self::assertSame([Fixture::ADMIN_USER_LOGIN], $postedFor);
    }

    private function assertFormOffersTheCurrentNonce(string $html): void
    {
        $nonce = Nonce::getNonce(Controller::UNSUBSCRIBE_TRIAL_REQUEST_EMAILS_NONCE);
        self::assertStringContainsString('<input type="hidden" name="nonce" value="' . $nonce . '"/>', $html);
        self::assertStringContainsString('name="confirm"', $html);
    }

    private function dispatchUnsubscribe(string $login, string $token, bool $confirm = false, ?string $nonce = null): string
    {
        $_GET = [
            'module' => 'Marketplace',
            'action' => 'unsubscribeTrialRequestEmails',
            'login' => $login,
            'token' => $token,
        ];

        if ($confirm) {
            $_GET['confirm'] = '1';
            $_GET['nonce'] = $nonce ?? Nonce::getNonce(Controller::UNSUBSCRIBE_TRIAL_REQUEST_EMAILS_NONCE);
        }

        // the link is opened from an email, so the action must work without a session
        Access::getInstance()->setSuperUserAccess(false);
        Access::getInstance()->reloadAccess();
        $this->assertTrue(Piwik::isUserIsAnonymous());

        return FrontController::getInstance()->fetchDispatch('Marketplace', 'unsubscribeTrialRequestEmails');
    }

    private function unsubscribeToken(string $login): string
    {
        $token = StaticContainer::get(UnsubscribeToken::class)->generate($login);
        self::assertNotNull($token, "No user '$login' to sign an unsubscribe token for");

        return $token;
    }

    /**
     * @return mixed the stored value, or null when the user never set it
     */
    private function getNotifySetting(string $login)
    {
        return StaticContainer::get(UserScopedSettingsAccessManager::class)
            ->get('Marketplace', $login, UserSettings::NOTIFY_ON_PLUGIN_REQUEST);
    }

    /**
     * @param array<string, string> $params
     */
    private function dispatch(string $action, array $params = []): string
    {
        $_GET = array_merge(['module' => 'Marketplace', 'action' => $action, 'format' => 'JSON'], $params);

        return Access::doAsSuperUser(function () use ($action) {
            return FrontController::getInstance()->fetchDispatch('Marketplace', $action);
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function searchPlugins(): array
    {
        $_GET['module'] = 'Marketplace';
        $_GET['action'] = 'searchPlugins';
        $_GET['format'] = 'JSON';

        $response = Access::doAsSuperUser(function () {
            return FrontController::getInstance()->fetchDispatch('Marketplace', 'searchPlugins');
        });

        return json_decode($response, true);
    }

    public function provideContainerConfig()
    {
        // these actions dispatch through the container, so the Client they reach has to answer out
        // of the fixtures served by this mock service rather than the real Marketplace.
        $this->service = new Service();
        $this->service->setOnDownloadCallback(function ($action) {
            return $this->service->getFixtureContent($this->fixtureFor($action));
        });
        $this->service->setOnFetchCallback(function ($action) {
            foreach ($this->pluginInfoAnswers as $pluginName => $answer) {
                if ($action !== sprintf('plugins/%s/info', $pluginName)) {
                    continue;
                }

                if ($this->onPluginInfoRequest !== null) {
                    ($this->onPluginInfoRequest)($pluginName);
                }

                if ($answer instanceof \Exception) {
                    throw $answer;
                }

                if (is_array($answer)) {
                    return $answer;
                }

                return json_decode($this->service->getFixtureContent($answer), true);
            }

            // anything else is answered out of the fixtures fixtureFor() wires up
            return null;
        });

        $installer = $this->createMock(PluginInstaller::class);
        $installer->method('installOrUpdatePluginFromMarketplace')->willReturnCallback(
            function ($pluginName) {
                $this->installedPlugins[] = $pluginName;
                if ($this->installFailure !== null) {
                    throw $this->installFailure;
                }
            }
        );

        // installing asks for the password again unless it was confirmed recently
        $passwordVerifier = $this->createMock(PasswordVerifier::class);
        $passwordVerifier->method('requirePasswordVerifiedRecently')->willReturn(true);

        return [
            'dev.forced_plugin_update_result' => [],
            'Piwik\Plugins\Marketplace\Api\Service' => DI::value($this->service),
            'Piwik\Plugins\CorePluginsAdmin\PluginInstaller' => DI::value($installer),
            PasswordVerifier::class => DI::value($passwordVerifier),
        ];
    }

    private function fixtureFor(string $action): string
    {
        // exact matches, so a call these tests do not expect - 'plugins/checkUpdates' or a
        // per-plugin 'plugins/Foo/info' - fails loudly instead of being handed the list
        if ($action === 'themes') {
            return 'v2.0_themes.json';
        }

        if ($action === 'plugins') {
            return $this->pluginsFixture;
        }

        if ($action === 'consumer') {
            return 'v2.0_consumer-access_token-consumer2_paid1.json';
        }

        if ($action === 'info') {
            // the license banners an admin page renders resolve their login link from this
            return 'emptyObjectResponse.json';
        }

        if ($action === 'plugins/NotOnTheMarketplace/info') {
            // the one name a test deliberately asks for and the Marketplace does not have
            return 'emptyObjectResponse.json';
        }

        throw new \Exception(sprintf('No fixture wired up for the Marketplace action "%s"', $action));
    }
}
