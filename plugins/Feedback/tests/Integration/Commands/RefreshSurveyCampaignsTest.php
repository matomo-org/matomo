<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Integration\Commands;

use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Option;
use Piwik\Piwik;
use Piwik\Plugins\Feedback\Survey\CampaignStore;
use Piwik\Tests\Framework\TestCase\ConsoleCommandTestCase;

/**
 * @group Feedback
 * @group Survey
 */
class RefreshSurveyCampaignsTest extends ConsoleCommandTestCase
{
    // 2027-01-15 00:00:00 UTC, before every end date in the fixture
    private const NOW = 1800057600;

    private int $requests = 0;

    private int $status = 200;

    /**
     * @var array<string, mixed>
     */
    private array $originalGeneral;

    public function setUp(): void
    {
        parent::setUp();

        Date::$now = self::NOW;
        $this->originalGeneral = Config::getInstance()->General;
        $general = $this->originalGeneral;
        $general['enable_internet_features'] = 1;
        Config::getInstance()->General = $general;

        Option::delete('Feedback.surveyCampaigns');

        Piwik::addAction('Http.sendHttpRequest', function ($url, $params, &$response, &$status, &$headers) {
            $this->requests++;
            $response = (string) file_get_contents(__DIR__ . '/../../resources/survey-campaigns/mixed-priority.json');
            $status = $this->status;
        });
    }

    public function tearDown(): void
    {
        Config::getInstance()->General = $this->originalGeneral;
        Date::$now = null;

        parent::tearDown();
    }

    public function testTheCommandStoresTheCampaigns(): void
    {
        $result = $this->applicationTester->run(['command' => 'feedback:refresh-survey-campaigns']);

        $this->assertSame(0, $result, $this->getCommandDisplayOutputErrorMessage());
        $this->assertSame(1, $this->requests);
        $this->assertCount(2, StaticContainer::get(CampaignStore::class)->getCampaigns());
    }

    public function testTheCommandFailsAndStoresNoCampaignsWhenTheMarketplaceFails(): void
    {
        $this->status = 500;

        $result = $this->applicationTester->run(['command' => 'feedback:refresh-survey-campaigns']);

        $this->assertSame(1, $result, $this->getCommandDisplayOutputErrorMessage());
        $this->assertSame([], StaticContainer::get(CampaignStore::class)->getCampaigns());
        $this->assertNotNull(StaticContainer::get(CampaignStore::class)->getRefreshedAt());
    }
}
