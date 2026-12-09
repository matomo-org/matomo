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
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\InMemoryCampaignStore;
use Piwik\Plugins\Feedback\Survey\CampaignStore;

/**
 * @group Feedback
 * @group Survey
 */
class CampaignStoreTest extends TestCase
{
    // 2027-03-31 12:00:00 UTC
    private const NOW = 1806494400;

    private InMemoryCampaignStore $store;

    public function setUp(): void
    {
        parent::setUp();

        Date::$now = self::NOW;
        $this->store = new InMemoryCampaignStore(new CampaignParser());
    }

    public function tearDown(): void
    {
        Date::$now = null;

        parent::tearDown();
    }

    public function testNothingStoredReadsAsNoCampaignsAndTheDefaultInterval(): void
    {
        $this->assertSame([], $this->store->getCampaigns());
        $this->assertSame(12, $this->store->getInvitationIntervalMonths());
        $this->assertNull($this->store->getRefreshedAt());
    }

    public function testSavedCampaignsAreReturnedAsStored(): void
    {
        $campaigns = [$this->campaign('a', '2027-12-31'), $this->campaign('b', '2028-01-31')];
        $this->store->save(['campaigns' => $campaigns, 'invitationIntervalMonths' => 6]);

        $this->assertSame($campaigns, $this->store->getCampaigns());
        $this->assertSame(6, $this->store->getInvitationIntervalMonths());
        $this->assertSame(self::NOW, $this->store->getRefreshedAt());
    }

    public function testACampaignIsReturnedOnItsEndDateButNotAfter(): void
    {
        $this->store->save(['campaigns' => [
            $this->campaign('ended', '2027-03-30'),
            $this->campaign('ends-today', '2027-03-31'),
        ], 'invitationIntervalMonths' => 12]);

        $this->assertSame(['ends-today'], array_column($this->store->getCampaigns(), 'id'));
    }

    public function testSaveEmptyReplacesTheCampaigns(): void
    {
        $this->store->save(['campaigns' => [$this->campaign('a', '2027-12-31')], 'invitationIntervalMonths' => 6]);
        Date::$now = self::NOW + 3600;

        $this->store->saveEmpty();

        $this->assertSame([], $this->store->getCampaigns());
        $this->assertSame(12, $this->store->getInvitationIntervalMonths());
        $this->assertSame(self::NOW + 3600, $this->store->getRefreshedAt());
    }

    public function testAListNotRefreshedForTwoDaysIsNotReturned(): void
    {
        $this->store->save(['campaigns' => [$this->campaign('a', '2027-12-31')], 'invitationIntervalMonths' => 12]);

        Date::$now = self::NOW + CampaignStore::MAX_AGE_SECONDS - 1;
        $this->assertCount(1, $this->store->getCampaigns());

        Date::$now = self::NOW + CampaignStore::MAX_AGE_SECONDS;
        $this->assertSame([], $this->store->getCampaigns());
    }

    public function testNoCampaignsAreReturnedWhileInternetFeaturesAreDisabled(): void
    {
        $this->store->save(['campaigns' => [$this->campaign('a', '2027-12-31')], 'invitationIntervalMonths' => 12]);
        $this->store->internetEnabled = false;

        $this->assertSame([], $this->store->getCampaigns());
    }

    public function testACorruptValueReadsAsNothingStored(): void
    {
        $this->store->option = '{"campaigns": "x"';

        $this->assertSame([], $this->store->getCampaigns());
        $this->assertSame(12, $this->store->getInvitationIntervalMonths());
        $this->assertNull($this->store->getRefreshedAt());
    }

    public function testInvalidEntriesInTheStoredValueAreLeftOut(): void
    {
        $this->store->option = (string) json_encode([
            'refreshedAt' => self::NOW,
            'invitationIntervalMonths' => 12,
            'campaigns' => [
                'not a campaign',
                ['id' => 'no-end-date', 'enabled' => true, 'surveyUrl' => 'https://example-survey-tool.com/s/a', 'percentage' => 5],
                array_merge($this->campaign('disabled', '2027-12-31'), ['enabled' => false]),
                $this->campaign('valid', '2027-12-31'),
            ],
        ]);

        $this->assertSame(['valid'], array_column($this->store->getCampaigns(), 'id'));
    }

    private function campaign(string $id, string $endDate): array
    {
        return [
            'id' => $id,
            'enabled' => true,
            'endDate' => $endDate,
            'surveyUrl' => 'https://example-survey-tool.com/s/' . $id,
            'percentage' => 50,
        ];
    }
}
