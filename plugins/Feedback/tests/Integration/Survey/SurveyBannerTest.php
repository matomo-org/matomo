<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Integration\Survey;

use Piwik\API\Request;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Http\BadRequestException;
use Piwik\NoAccessException;
use Piwik\Piwik;
use Piwik\Plugins\Feedback\API;
use Piwik\Plugins\Feedback\Feedback;
use Piwik\Plugins\Feedback\Survey\CampaignStore;
use Piwik\Plugins\Feedback\Survey\SurveyBanner;
use Piwik\Plugins\Feedback\UserSettings;
use Piwik\Settings\Storage\Backend\PluginSettingsTable;
use Piwik\Settings\Storage\UserScopedSettingsAccessManager;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * Shows, dismisses and turns off survey invitations with Matomo's own storage, access and events,
 * each step in a fresh request.
 *
 * @group Feedback
 * @group Survey
 * @group SurveyBanner
 */
class SurveyBannerTest extends IntegrationTestCase
{
    private const NOW = 1767225600; // 2026-01-01 00:00:00 UTC

    private CampaignStore $store;

    private int $outboundRequests = 0;

    /**
     * @var array<string, mixed>
     */
    private array $originalGeneral;

    public function setUp(): void
    {
        parent::setUp();

        Date::$now = self::NOW;
        Fixture::createWebsite('2025-01-01 00:00:00');

        $this->originalGeneral = Config::getInstance()->General;
        $general = $this->originalGeneral;
        $general['enable_internet_features'] = 1;
        Config::getInstance()->General = $general;

        Piwik::addAction('Http.sendHttpRequest', function () {
            $this->outboundRequests++;
        });

        $this->store = StaticContainer::get(CampaignStore::class);
        $this->saveCampaigns([$this->campaign('a'), $this->campaign('b')]);

        $this->logInAs('alice');
    }

    public function tearDown(): void
    {
        Config::getInstance()->General = $this->originalGeneral;
        PluginSettingsTable::removeAllUserSettingsForUser('alice');
        PluginSettingsTable::removeAllUserSettingsForUser('bob');
        Date::$now = null;
        unset($_GET['idSite']);

        parent::tearDown();
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
        ];
    }

    public function testDismissalLastsIntoTheNextSession(): void
    {
        $this->assertCampaignShown('a');

        $this->newRequest();
        $this->api()->dismissSurveyCampaign('a');

        // a later session, or another device, reads the same stored state
        $this->newRequest();
        $this->assertCampaignShown(null);
        $this->assertTrue($this->banner()->isActive(1));

        Date::$now = self::NOW + SurveyBanner::COOLDOWN_SECONDS;
        $this->newRequest();
        $this->assertCampaignShown(null, 'the interval started by "a" still holds back "b"');
        $this->assertFalse($this->banner()->isActive(1));
    }

    public function testTheShownCampaignStaysAcrossPageLoads(): void
    {
        $this->assertCampaignShown('a');

        Date::$now = self::NOW + 86400;
        $this->newRequest();
        $this->assertCampaignShown('a');
    }

    public function testUsersAreIndependent(): void
    {
        $this->assertCampaignShown('a');
        $this->api()->dismissSurveyCampaign('a');

        $this->logInAs('bob');
        $this->assertCampaignShown('a');

        $this->logInAs('alice');
        $this->assertCampaignShown(null);
    }

    public function testANewCampaignIsShownOnceTheIntervalHasPassed(): void
    {
        $this->assertCampaignShown('a');
        $this->api()->dismissSurveyCampaign('a');

        Date::$now = Date::factory(self::NOW)->addMonth(12)->getTimestamp() - 1;
        $this->saveCampaigns([$this->campaign('a'), $this->campaign('b')]);
        $this->newRequest();
        $this->assertCampaignShown(null);

        Date::$now = Date::factory(self::NOW)->addMonth(12)->getTimestamp();
        $this->saveCampaigns([$this->campaign('a'), $this->campaign('b')]);
        $this->newRequest();
        $this->assertCampaignShown('b');
    }

    public function testEditingOrReEnablingACampaignKeepsItsDismissal(): void
    {
        $this->assertCampaignShown('a');
        $this->api()->dismissSurveyCampaign('a');

        $this->saveCampaigns([$this->campaign('a', ['enabled' => false])]);
        $this->saveCampaigns([$this->campaign('a', [
            'bannerText' => 'A new text',
            'ctaText' => 'Start',
            'surveyUrl' => 'https://example-survey-tool.com/s/a-v2',
            'userTypes' => ['view'],
        ])]);

        Date::$now = Date::factory(self::NOW)->addMonth(13)->getTimestamp();
        $this->saveCampaigns([$this->campaign('a', ['bannerText' => 'A new text'])]);
        $this->newRequest();
        $this->assertCampaignShown(null);
    }

    public function testTurningInvitationsOffAndOnAgain(): void
    {
        $this->assertCampaignShown('a');

        $this->saveShowInvitations(false);
        $this->newRequest();
        $this->assertCampaignShown(null);
        $this->assertFalse($this->banner()->isActive(1));

        $this->saveShowInvitations(true);
        $this->newRequest();
        $this->assertCampaignShown('a');
    }

    public function testSavingThePreferenceKeepsTheOtherStoredValues(): void
    {
        $access = StaticContainer::get(UserScopedSettingsAccessManager::class);
        $access->set('Feedback', 'alice', 'nextFeedbackReminder', '2026-06-01');
        $this->assertCampaignShown('a');
        $this->api()->dismissSurveyCampaign('a');

        $this->saveShowInvitations(false);

        $this->assertSame('2026-06-01', $access->getAll('Feedback', 'alice')['nextFeedbackReminder']);
        $stored = $access->getAll('FeedbackSurvey', 'alice');
        $this->assertSame(['id' => 'a', 'at' => self::NOW], $stored['surveyInvitation']);
        $this->assertSame(['a'], $stored['surveyDismissedCampaignIds']);
        $this->assertEquals(self::NOW, $stored['surveyDismissedAt']);
    }

    public function testADismissalDuringAPersonalSettingsSaveIsKept(): void
    {
        $settings = new UserSettings();
        $this->assertTrue($settings->showSurveyInvitations->getValue());
        $this->api()->dismissSurveyCampaign('a');

        $settings->showSurveyInvitations->setValue(true);
        $settings->save();

        $this->newRequest();
        $this->assertNull($this->banner()->getCampaignToShow(1));
        $this->assertTrue($this->banner()->isActive(1));
    }

    /**
     * @dataProvider getEncodedCampaignIds
     */
    public function testACampaignIdWithHtmlCharactersCanBeDismissedThroughTheHttpApi(string $id): void
    {
        $this->saveCampaigns([$this->campaign($id, ['surveyUrl' => 'https://example-survey-tool.com/s/1'])]);
        $this->newRequest();
        $this->assertCampaignShown($id);

        Request::processRequest('Feedback.dismissSurveyCampaign', ['campaignId' => $id, 'format' => 'original']);

        $this->newRequest();
        $this->assertNull($this->banner()->getCampaignToShow(1));
    }

    /**
     * @return array<string, array{string}>
     */
    public function getEncodedCampaignIds(): array
    {
        return [
            'ampersand' => ['a&b'],
            'angle brackets and quotes' => ['<a href="x">\'b\'</a>'],
            'an HTML entity' => ['x&amp;y'],
        ];
    }

    public function testTheSettingIsOnByDefault(): void
    {
        $this->assertTrue((new UserSettings())->showSurveyInvitations->getValue());
    }

    public function testTheSettingIsNotOfferedWhenInternetFeaturesAreDisabled(): void
    {
        $general = Config::getInstance()->General;
        $general['enable_internet_features'] = 0;
        Config::getInstance()->General = $general;

        $this->assertNull((new UserSettings())->showSurveyInvitations);
    }

    public function testTheSettingIsNotOfferedWhenWhiteLabelIsActivated(): void
    {
        $settings = new class extends UserSettings {
            protected $pluginName = 'Feedback';

            protected function isWhiteLabelActivated(): bool
            {
                return true;
            }
        };

        $this->assertNull($settings->showSurveyInvitations);
    }

    public function testDismissRejectsAnUnknownCampaign(): void
    {
        $this->expectException(BadRequestException::class);

        $this->api()->dismissSurveyCampaign('unknown');
    }

    public function testDismissRejectsAnonymousUsers(): void
    {
        FakeAccess::clearAccess(false, [], [], 'anonymous');

        $this->expectException(NoAccessException::class);

        $this->api()->dismissSurveyCampaign('a');
    }

    public function testEventIsTrueWhileTheBannerIsShown(): void
    {
        $this->assertTrue($this->postIsSurveyBannerActive(false));
    }

    public function testEventIsTrueDuringTheCooldown(): void
    {
        $this->api()->dismissSurveyCampaign('a');
        $this->api()->dismissSurveyCampaign('b');
        $this->newRequest();

        $this->assertCampaignShown(null);
        $this->assertTrue($this->postIsSurveyBannerActive(false));
    }

    public function testEventIsLeftUnchangedWithoutABanner(): void
    {
        $this->saveCampaigns([]);
        $this->newRequest();

        $this->assertFalse($this->postIsSurveyBannerActive(false));
        $this->assertTrue($this->postIsSurveyBannerActive(true));
    }

    public function testTheFeedbackQuestionIsHiddenWhileTheBannerIsShownAndDuringTheCooldown(): void
    {
        StaticContainer::get(UserScopedSettingsAccessManager::class)->set('Feedback', 'alice', 'nextFeedbackReminder', '2025-06-01');

        $this->assertFalse($this->feedback()->showQuestionBanner());

        $this->api()->dismissSurveyCampaign('a');
        $this->newRequest();
        $this->assertFalse($this->feedback()->showQuestionBanner());

        Date::$now = self::NOW + SurveyBanner::COOLDOWN_SECONDS;
        $this->newRequest();
        $this->assertTrue($this->feedback()->showQuestionBanner());
    }

    public function testPageShowsTheBannerToAViewUserWithoutTheFeedbackQuestion(): void
    {
        $pageHtml = '<html><body class="x">content</body></html>';
        $this->feedback()->renderViewsAndAddToPage($pageHtml);

        $this->assertStringContainsString('<body class="x"><div vue-entry="Feedback.SurveyBanner"', $pageHtml);
        $this->assertStringNotContainsString('Feedback.FeedbackQuestion', $pageHtml);
        $this->assertSame(0, $this->outboundRequests);
    }

    public function testPageIsUnchangedWithoutABanner(): void
    {
        $this->saveCampaigns([]);
        $this->newRequest();

        $pageHtml = '<html><body>content</body></html>';
        $this->feedback()->renderViewsAndAddToPage($pageHtml);

        $this->assertSame('<html><body>content</body></html>', $pageHtml);
    }

    public function testRenderingRecordsTheInvitationWithoutOutboundRequests(): void
    {
        $this->feedback()->renderSurveyBanner();

        $stored = StaticContainer::get(UserScopedSettingsAccessManager::class)->getAll('FeedbackSurvey', 'alice');
        $this->assertSame(['id' => 'a', 'at' => self::NOW], $stored['surveyInvitation']);
        $this->assertSame(0, $this->outboundRequests);
    }

    /**
     * @dataProvider getHostileTexts
     */
    public function testRenderedBannerEncodesCampaignText(string $text): void
    {
        $this->saveCampaigns([$this->campaign('a', ['bannerText' => $text, 'ctaText' => $text])]);
        $this->newRequest();

        $html = $this->feedback()->renderSurveyBanner();

        // the text stays inside the one attribute, with no markup or quote of its own
        $this->assertMatchesRegularExpression('/^<div vue-entry="Feedback\.SurveyBanner" banner="[^"<>\']*"><\/div>$/', trim($html));
        $props = $this->getBannerProps($html);
        $this->assertSame(trim($text), $props['bannerText']);
        $this->assertSame(trim($text), $props['ctaText']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public function getHostileTexts(): iterable
    {
        yield 'bold markup' => ['Tell us <b>what you think</b>'];
        yield 'script' => ['<script>alert(1)</script>'];
        yield 'attribute breakout' => ['" onmouseover="alert(1)'];
        yield 'single quotes' => ["' onmouseover='alert(1)"];
        yield 'formula prefix' => ['=HYPERLINK("https://example.com")'];
        yield 'plus prefix' => ['+1 for the new reports'];
        yield 'minus prefix' => ['-10% fewer clicks?'];
        yield 'at prefix' => ['@SUM(1+1)'];
        yield 'twig syntax' => ['{{ 7*7 }}'];
        yield 'multibyte' => ['Wie zufrieden sind Sie? 満足度 😀'];
        yield 'very long' => [str_repeat('Long text ', 500) . 'end'];
    }

    public function testRenderedBannerUsesTheDefaultCtaText(): void
    {
        Fixture::loadAllTranslations();
        $this->saveCampaigns([$this->campaign('a', ['ctaText' => ''])]);
        $this->newRequest();

        $props = $this->getBannerProps($this->feedback()->renderSurveyBanner());
        Fixture::resetTranslations();

        $this->assertSame('Go to Survey', $props['ctaText']);
    }

    private function assertCampaignShown(?string $expectedId, string $message = ''): void
    {
        $campaign = $this->banner()->getCampaignToShow(1);
        $this->assertSame($expectedId, $campaign['id'] ?? null, $message);

        if (null !== $campaign) {
            $this->banner()->recordShown($campaign);
        }
    }

    private function postIsSurveyBannerActive(bool $initial): bool
    {
        $isActive = $initial;
        Piwik::postEvent('Feedback.isSurveyBannerActive', [&$isActive]);

        return $isActive;
    }

    /**
     * @return array<string, string>
     */
    private function getBannerProps(string $html): array
    {
        $this->assertSame(1, preg_match('/ banner="([^"]*)"/', $html, $matches), $html);

        return json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5), true);
    }

    private function saveShowInvitations(bool $show): void
    {
        $settings = new UserSettings();
        $settings->showSurveyInvitations->setValue($show);
        $settings->save();
    }

    private function logInAs(string $login): void
    {
        FakeAccess::clearAccess(false, [], [1], $login);
        $this->newRequest();
    }

    /**
     * Discards what the last request memorised, as the next page load would.
     */
    private function newRequest(): void
    {
        StaticContainer::getContainer()->set(SurveyBanner::class, StaticContainer::getContainer()->make(SurveyBanner::class));
        $_GET['idSite'] = '1';
    }

    private function banner(): SurveyBanner
    {
        return StaticContainer::get(SurveyBanner::class);
    }

    private function api(): API
    {
        return StaticContainer::get(API::class);
    }

    /**
     * @return Feedback&\PHPUnit\Framework\MockObject\MockObject
     */
    private function feedback(): Feedback
    {
        $feedback = $this->createPartialMock(Feedback::class, ['isDisabledInTestMode']);
        $feedback->method('isDisabledInTestMode')->willReturn(false);

        return $feedback;
    }

    /**
     * @param list<array<string, mixed>> $campaigns
     */
    private function saveCampaigns(array $campaigns): void
    {
        $this->store->save([
            'campaigns' => array_values(array_filter($campaigns, function (array $campaign) {
                return $campaign['enabled'];
            })),
            'invitationIntervalMonths' => 12,
        ]);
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
