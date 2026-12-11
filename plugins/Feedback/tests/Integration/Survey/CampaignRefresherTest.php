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
use Piwik\Plugins\Feedback\Survey\CampaignRefresher;
use Piwik\Plugins\Feedback\Survey\CampaignStore;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group Feedback
 * @group Survey
 */
class CampaignRefresherTest extends IntegrationTestCase
{
    // 2027-01-15 00:00:00 UTC, before every end date in the fixture
    private const NOW = 1800057600;

    private const URL = 'http://local.plugins.matomo.org/api/2.0/survey-campaigns';

    /**
     * @var array<int, array{url: string, method: string}>
     */
    private array $requests = [];

    /**
     * @var callable(): array{status: int|null, data: string|null}
     */
    private $respond;

    private int $refreshedEvents = 0;

    private CampaignStore $store;

    /**
     * @var array<string, mixed>
     */
    private array $originalGeneral;

    public function setUp(): void
    {
        parent::setUp();

        Date::$now = self::NOW;
        $this->originalGeneral = Config::getInstance()->General;
        $this->setInternetEnabled(true);

        Piwik::addAction('Http.sendHttpRequest', function ($url, $params, &$response, &$status, &$headers) {
            $this->requests[] = ['url' => $url, 'method' => $params['httpMethod']];
            $answer = ($this->respond)();
            $response = $answer['data'];
            $status = $answer['status'];
        });
        Piwik::addAction('Feedback.surveyCampaignsRefreshed', function () {
            $this->refreshedEvents++;
        });

        $this->store = StaticContainer::get(CampaignStore::class);
    }

    public function tearDown(): void
    {
        Config::getInstance()->General = $this->originalGeneral;
        Date::$now = null;

        parent::tearDown();
    }

    public function testAValidResponseIsStoredAndAnnounced(): void
    {
        $this->respondWith(200, $this->getFixture());

        $this->assertTrue($this->refresh());

        $this->assertSame(['cloud-2027-q2', 'pp-2027-q1'], array_column($this->store->getCampaigns(), 'id'));
        $this->assertSame(12, $this->store->getInvitationIntervalMonths());
        $this->assertSame(1, $this->refreshedEvents);
    }

    public function testTheRequestIsOnePlainGetOfTheConfiguredUrl(): void
    {
        $this->respondWith(200, $this->getFixture());

        $this->refresh();

        // no uid, version or any other parameter, so every installation asks for the same URL
        $this->assertSame([['url' => self::URL, 'method' => 'GET']], $this->requests);
    }

    public function testAPartlyInvalidResponseKeepsOnlyTheValidCampaigns(): void
    {
        $data = json_decode($this->getFixture(), true);
        $data['invitationIntervalMonths'] = 9;
        $data['campaigns'][0]['surveyUrl'] = 'http://example-survey-tool.com/s/cloud';
        $data['campaigns'][] = ['id' => 'incomplete', 'enabled' => true];
        $this->respondWith(200, (string) json_encode($data));

        $this->assertTrue($this->refresh());

        $this->assertSame(['pp-2027-q1'], array_column($this->store->getCampaigns(), 'id'));
        $this->assertSame(9, $this->store->getInvitationIntervalMonths());
    }

    public function testAnInvalidResponseEmptiesTheList(): void
    {
        $this->storeFixtureCampaigns();
        $this->respondWith(200, '<html>Maintenance</html>');

        $this->assertFalse($this->refresh());

        $this->assertEmptied();
    }

    public function testAnErrorStatusEmptiesTheList(): void
    {
        $this->storeFixtureCampaigns();
        // a body that would be valid, so only the status can make this fail
        $this->respondWith(503, $this->getFixture());

        $this->assertFalse($this->refresh());

        $this->assertEmptied();
    }

    public function testAnUnreachableMarketplaceEmptiesTheList(): void
    {
        $this->storeFixtureCampaigns();
        $this->respond = function () {
            throw new \Exception('Error while connecting to: local.plugins.matomo.org');
        };

        $this->assertFalse($this->refresh());

        $this->assertEmptied();
    }

    public function testWithInternetFeaturesDisabledNothingIsRequestedAndTheListIsEmptied(): void
    {
        $this->storeFixtureCampaigns();
        $this->setInternetEnabled(false);
        $this->respondWith(200, $this->getFixture());

        $this->assertFalse($this->refresh());

        $this->assertSame([], $this->requests);
        $this->setInternetEnabled(true);
        $this->assertEmptied();
    }

    public function testReadingTheCampaignsNeverContactsTheMarketplace(): void
    {
        // a slow Marketplace: a page load waiting for it would take this long
        $this->respond = function () {
            sleep(5);

            return ['status' => 200, 'data' => $this->getFixture()];
        };

        $start = microtime(true);
        // nothing stored yet, and a stored list too old to be served
        $this->store->getCampaigns();
        $this->store->getInvitationIntervalMonths();
        $this->store->saveEmpty();
        Date::$now = self::NOW + CampaignStore::MAX_AGE_SECONDS;
        $this->store->getCampaigns();

        $this->assertSame([], $this->requests);
        $this->assertLessThan(1, microtime(true) - $start);
    }

    private function refresh(): bool
    {
        return StaticContainer::get(CampaignRefresher::class)->refresh();
    }

    private function storeFixtureCampaigns(): void
    {
        $this->respondWith(200, $this->getFixture());
        $this->refresh();
        $this->assertCount(2, $this->store->getCampaigns());
        $this->requests = [];
        $this->refreshedEvents = 0;
    }

    private function assertEmptied(): void
    {
        $this->assertSame([], $this->store->getCampaigns());
        $this->assertSame(12, $this->store->getInvitationIntervalMonths());
        $this->assertSame(0, $this->refreshedEvents);
    }

    private function respondWith(int $status, string $data): void
    {
        $this->respond = function () use ($status, $data) {
            return ['status' => $status, 'data' => $data];
        };
    }

    private function getFixture(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../resources/survey-campaigns/mixed-priority.json');
    }

    private function setInternetEnabled(bool $enabled): void
    {
        $general = Config::getInstance()->General;
        $general['enable_internet_features'] = (int) $enabled;
        Config::getInstance()->General = $general;
    }
}
