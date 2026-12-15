<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Unit\Survey;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Piwik\Date;
use Piwik\Http\BadRequestException;
use Piwik\Plugins\Feedback\Survey\CampaignParser;
use Piwik\Plugins\Feedback\Survey\CampaignSelector;
use Piwik\Plugins\Feedback\Survey\SurveyBanner;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\InMemoryCampaignStore;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\InMemoryUserSettings;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\TestSurveyBanner;

/**
 * @group Feedback
 * @group SurveyBanner
 */
class SurveyBannerTest extends TestCase
{
    private const NOW = 1767225600; // 2026-01-01 00:00:00 UTC
    private const DAY = 86400;

    /**
     * @var CampaignSelector&MockObject
     */
    private $selector;

    private InMemoryCampaignStore $store;

    private InMemoryUserSettings $userSettings;

    private TestSurveyBanner $banner;

    /**
     * @var list<array<string, mixed>>
     */
    private array $eligible = [];

    public function setUp(): void
    {
        parent::setUp();

        Date::$now = self::NOW;
        $this->store = new InMemoryCampaignStore(new CampaignParser());
        $this->store->save(['campaigns' => [$this->campaign('a'), $this->campaign('b')], 'invitationIntervalMonths' => 12]);
        $this->selector = $this->createMock(CampaignSelector::class);
        $this->selector->method('getEligibleCampaigns')->willReturnCallback(function () {
            return $this->eligible;
        });
        $this->userSettings = new InMemoryUserSettings();
        $this->banner = $this->makeBanner();
    }

    public function tearDown(): void
    {
        Date::$now = null;
        parent::tearDown();
    }

    public function testShowsFirstEligibleCampaign(): void
    {
        $this->eligible = [$this->campaign('a'), $this->campaign('b')];

        $this->assertSame('a', $this->banner->getCampaignToShow(1)['id']);
        $this->assertTrue($this->banner->isActive(1));
    }

    public function testShowsNothingToAnonymousUser(): void
    {
        $this->eligible = [$this->campaign('a')];
        $this->banner->anonymous = true;

        $this->assertNull($this->banner->getCampaignToShow(1));
        $this->assertFalse($this->banner->isActive(1));
        $this->assertSame(0, $this->userSettings->getAllCalls);
    }

    public function testDoesNotReadUserSettingsWithoutEligibleCampaign(): void
    {
        $this->assertNull($this->banner->getCampaignToShow(1));
        $this->assertSame(0, $this->userSettings->getAllCalls);
    }

    public function testReadsEachStoreOncePerRequest(): void
    {
        $this->eligible = [$this->campaign('a')];

        $this->banner->getCampaignToShow(1);
        $this->banner->isActive(1);
        $this->banner->getCampaignToShow(2);
        $this->banner->isActive(null);

        $this->assertSame(2, $this->userSettings->getAllCalls);
    }

    public function testDecidingDoesNotWrite(): void
    {
        $this->eligible = [$this->campaign('a')];

        $this->banner->getCampaignToShow(1);
        $this->banner->isActive(1);

        $this->assertSame(0, $this->userSettings->setCalls);
    }

    public function testSkipsCampaignWithoutBannerText(): void
    {
        $this->eligible = [
            $this->campaign('blank', ['bannerText' => '   ']),
            $this->campaign('missing', ['bannerText' => null]),
            $this->campaign('array', ['bannerText' => ['x']]),
            $this->campaign('b'),
        ];

        $this->assertSame('b', $this->banner->getCampaignToShow(1)['id']);
    }

    public function testShowsNothingWhenInvitationsAreTurnedOff(): void
    {
        $this->eligible = [$this->campaign('a')];
        $this->setUserValue(SurveyBanner::SETTING_SHOW_INVITATIONS, '0');

        $this->assertNull($this->banner->getCampaignToShow(1));
        $this->assertFalse($this->banner->isActive(1));
    }

    public function testShowsAgainWhenInvitationsAreTurnedBackOn(): void
    {
        $this->eligible = [$this->campaign('a')];
        $this->setUserValue(SurveyBanner::SETTING_SHOW_INVITATIONS, '1');

        $this->assertSame('a', $this->banner->getCampaignToShow(1)['id']);
    }

    public function testKeepsShowingTheSameCampaignOnLaterPages(): void
    {
        $this->eligible = [$this->campaign('a')];
        $this->banner->recordShown($this->campaign('a'));

        Date::$now = self::NOW + 3 * self::DAY;

        $this->assertSame('a', $this->makeBanner()->getCampaignToShow(1)['id']);
    }

    public function testRecordShownKeepsTheStartOfTheInterval(): void
    {
        $this->banner->recordShown($this->campaign('a'));
        Date::$now = self::NOW + self::DAY;
        $this->banner->recordShown($this->campaign('a'));

        $this->assertSame(['id' => 'a', 'at' => self::NOW], $this->userSettings->values['FeedbackSurvey/alice']['surveyInvitation']);
        $this->assertSame(1, $this->userSettings->setCalls);
    }

    public function testDismissHidesTheCampaignAndStartsTheCooldown(): void
    {
        $this->eligible = [$this->campaign('a'), $this->campaign('b')];
        $this->banner->recordShown($this->campaign('a'));

        $this->banner->dismiss('a');

        $this->assertNull($this->banner->getCampaignToShow(1));
        $this->assertTrue($this->banner->isActive(1));
        $this->assertSame(['a'], $this->userSettings->values['FeedbackSurvey/alice']['surveyDismissedCampaignIds']);
        $this->assertSame(self::NOW, $this->userSettings->values['FeedbackSurvey/alice']['surveyDismissedAt']);
    }

    public function testCooldownLastsExactlyFourteenDays(): void
    {
        $this->eligible = [$this->campaign('b')];
        $this->setUserValue('surveyDismissedAt', (string) self::NOW);

        Date::$now = self::NOW + SurveyBanner::COOLDOWN_SECONDS - 1;
        $justBefore = $this->makeBanner();
        $this->assertTrue($justBefore->isActive(1));
        $this->assertNull($justBefore->getCampaignToShow(1));

        Date::$now = self::NOW + SurveyBanner::COOLDOWN_SECONDS;
        $atEnd = $this->makeBanner();
        $this->assertSame('b', $atEnd->getCampaignToShow(1)['id']);
    }

    public function testCooldownKeepsOtherBannersAwayEvenWhenInvitationsAreTurnedOff(): void
    {
        $this->setUserValue('surveyDismissedAt', (string) self::NOW);
        $this->setUserValue(SurveyBanner::SETTING_SHOW_INVITATIONS, '0');

        $this->assertTrue($this->banner->isActive(1));
    }

    public function testDismissedCampaignIsNeverShownAgain(): void
    {
        $this->eligible = [$this->campaign('a')];
        $this->setUserValue('surveyDismissedCampaignIds', ['a']);

        Date::$now = self::NOW + 5 * 365 * self::DAY;

        $this->assertNull($this->makeBanner()->getCampaignToShow(1));
    }

    public function testNewCampaignWaitsForTheInvitationInterval(): void
    {
        // 2026-01-01 + 12 months = 2027-01-01
        $intervalEnd = 1798761600;
        $this->eligible = [$this->campaign('b')];
        $this->setUserValue('surveyInvitation', ['id' => 'a', 'at' => self::NOW]);

        Date::$now = $intervalEnd - 1;
        $this->assertNull($this->makeBanner()->getCampaignToShow(1));

        Date::$now = $intervalEnd;
        $this->assertSame('b', $this->makeBanner()->getCampaignToShow(1)['id']);
    }

    public function testInvitationIntervalComesFromTheStore(): void
    {
        $this->store->save(['campaigns' => [$this->campaign('b')], 'invitationIntervalMonths' => 1]);
        $this->eligible = [$this->campaign('b')];
        $this->setUserValue('surveyInvitation', ['id' => 'a', 'at' => self::NOW]);

        // 2026-01-01 + 1 month = 2026-02-01
        Date::$now = 1769904000 - 1;
        $this->assertNull($this->makeBanner()->getCampaignToShow(1));

        Date::$now = 1769904000;
        $this->assertSame('b', $this->makeBanner()->getCampaignToShow(1)['id']);
    }

    public function testCooldownAndIntervalAreIndependent(): void
    {
        $this->eligible = [$this->campaign('b')];
        $this->setUserValue('surveyInvitation', ['id' => 'a', 'at' => self::NOW]);
        $this->setUserValue('surveyDismissedAt', (string) self::NOW);

        // the cooldown has ended, the interval has not
        Date::$now = self::NOW + 20 * self::DAY;
        $banner = $this->makeBanner();
        $this->assertFalse($banner->isActive(1));
        $this->assertNull($banner->getCampaignToShow(1));
    }

    public function testDismissedIdsKeepTheirDismissalWhenCampaignIsEdited(): void
    {
        $this->setUserValue('surveyDismissedCampaignIds', ['a']);
        $this->eligible = [$this->campaign('a', ['bannerText' => 'Edited text', 'surveyUrl' => 'https://example.com/new'])];

        $this->assertNull($this->banner->getCampaignToShow(1));
    }

    public function testUsersAreIndependent(): void
    {
        $this->eligible = [$this->campaign('a')];
        $this->banner->recordShown($this->campaign('a'));
        $this->banner->dismiss('a');

        $this->banner->login = 'bob';

        $this->assertSame('a', $this->banner->getCampaignToShow(1)['id']);
        $this->assertFalse(isset($this->userSettings->values['Feedback/bob']));
    }

    public function testDismissRejectsUnknownCampaign(): void
    {
        $this->expectException(BadRequestException::class);

        $this->banner->dismiss('not-a-campaign');
    }

    public function testDismissAcceptsTheShownCampaignAfterItLeftTheStore(): void
    {
        $this->setUserValue('surveyInvitation', ['id' => 'gone', 'at' => self::NOW]);

        $this->banner->dismiss('gone');

        $this->assertSame(['gone'], $this->userSettings->values['FeedbackSurvey/alice']['surveyDismissedCampaignIds']);
    }

    public function testDismissTwiceKeepsOneId(): void
    {
        $this->banner->dismiss('a');
        $this->banner->dismiss('a');

        $this->assertSame(['a'], $this->userSettings->values['FeedbackSurvey/alice']['surveyDismissedCampaignIds']);
    }

    public function testDismissKeepsADismissalWrittenByAnotherRequest(): void
    {
        $this->banner->dismiss('a');
        $this->userSettings->values['FeedbackSurvey/alice']['surveyDismissedCampaignIds'] = ['a', 'other-tab'];

        $this->banner->dismiss('b');

        $this->assertSame(['a', 'other-tab', 'b'], $this->userSettings->values['FeedbackSurvey/alice']['surveyDismissedCampaignIds']);
    }

    public function testDismissedIdsAreCappedKeepingTheMostRecent(): void
    {
        $old = array_map(fn(int $i) => 'old-' . $i, range(1, SurveyBanner::MAX_DISMISSED_IDS));
        $this->userSettings->values['FeedbackSurvey/alice']['surveyDismissedCampaignIds'] = $old;

        $this->banner->dismiss('a');

        $stored = $this->userSettings->values['FeedbackSurvey/alice']['surveyDismissedCampaignIds'];
        $this->assertCount(SurveyBanner::MAX_DISMISSED_IDS, $stored);
        $this->assertSame('old-2', $stored[0]);
        $this->assertSame('a', end($stored));
    }

    public function testCapNeverDropsAStoredCampaign(): void
    {
        $old = array_map(fn(int $i) => 'old-' . $i, range(1, SurveyBanner::MAX_DISMISSED_IDS - 1));
        $this->userSettings->values['FeedbackSurvey/alice']['surveyDismissedCampaignIds'] = array_merge(['b'], $old);

        $this->banner->dismiss('a');

        $stored = $this->userSettings->values['FeedbackSurvey/alice']['surveyDismissedCampaignIds'];
        $this->assertCount(SurveyBanner::MAX_DISMISSED_IDS, $stored);
        $this->assertSame(['b', 'old-2'], array_slice($stored, 0, 2));
    }

    public function testBannerViewDataDefaultsCtaText(): void
    {
        foreach (['', '   ', null, 5] as $ctaText) {
            $data = $this->banner->getBannerViewData($this->campaign('a', ['ctaText' => $ctaText]));
            $this->assertSame($this->expectedDefaultCtaText(), $data['ctaText']);
        }

        $campaign = $this->campaign('a');
        unset($campaign['ctaText']);
        $this->assertSame($this->expectedDefaultCtaText(), $this->banner->getBannerViewData($campaign)['ctaText']);
    }

    /**
     * @dataProvider getHostileTexts
     */
    public function testBannerViewDataKeepsTextAsItIs(string $text): void
    {
        $data = $this->banner->getBannerViewData($this->campaign('a', ['bannerText' => $text, 'ctaText' => $text]));

        $this->assertSame($text, $data['bannerText']);
        $this->assertSame($text, $data['ctaText']);
        $this->assertSame('https://example-survey-tool.com/s/a', $data['surveyUrl']);
        $this->assertSame('a', $data['campaignId']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public function getHostileTexts(): iterable
    {
        yield 'bold markup' => ['Tell us <b>what you think</b>'];
        yield 'script' => ['<script>alert(1)</script>'];
        yield 'attribute breakout' => ['" onmouseover="alert(1)'];
        yield 'quotes' => ['It\'s "quick"'];
        yield 'formula prefix' => ['=HYPERLINK("https://example.com")'];
        yield 'twig syntax' => ['{{ 7*7 }}'];
        yield 'multibyte' => ['Wie zufrieden sind Sie? 満足度 😀'];
        yield 'very long' => [str_repeat('Long text ', 500) . 'end'];
    }

    public function testBannerViewDataTrimsText(): void
    {
        $data = $this->banner->getBannerViewData($this->campaign('a', ['bannerText' => "  Hello \n", 'ctaText' => ' Go ']));

        $this->assertSame('Hello', $data['bannerText']);
        $this->assertSame('Go', $data['ctaText']);
    }

    private function makeBanner(): TestSurveyBanner
    {
        return new TestSurveyBanner($this->selector, $this->store, $this->userSettings);
    }

    /**
     * @param mixed $value
     */
    private function setUserValue(string $name, $value): void
    {
        $store = SurveyBanner::SETTING_SHOW_INVITATIONS === $name ? 'Feedback' : 'FeedbackSurvey';
        $this->userSettings->values[$store . '/alice'][$name] = $value;
        $this->banner = $this->makeBanner();
    }

    private function expectedDefaultCtaText(): string
    {
        // without a translator the key itself is returned
        return \Piwik\Piwik::translate('Feedback_GoToSurvey');
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function campaign(string $id, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'enabled' => true,
            'endDate' => '2099-12-31',
            'surveyUrl' => 'https://example-survey-tool.com/s/' . $id,
            'percentage' => 100,
            'bannerText' => 'Help us improve Matomo',
            'ctaText' => 'Take the survey',
        ], $overrides);
    }
}
