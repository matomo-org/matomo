<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Goals\tests\Integration;

use Piwik\Config;
use Piwik\Concurrency\LockBackend;
use Piwik\Concurrency\LockFactory;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Option;
use Piwik\Piwik;
use Piwik\Plugins\AIProviders\AIRequestDecision;
use Piwik\Plugins\AIProviders\Exception\AIProviderClientException;
use Piwik\Plugins\AIProviders\Exception\AIQuotaExceededException;
use Piwik\Plugins\AIProviders\Exception\AIProviderServerException;
use Piwik\Plugins\AIProviders\Model\AIProcessingSettings;
use Piwik\Plugins\Goals\API;
use Piwik\Plugins\Goals\Recommendations\AiRecommender;
use Piwik\Plugins\Goals\Recommendations\DeterministicRecommender;
use Piwik\Plugins\Goals\Recommendations\GoalRecommendationService;
use Piwik\Plugins\Goals\Recommendations\HomepageAnalyzer;
use Piwik\Plugins\Goals\Recommendations\ManualSuggestionRecommender;
use Piwik\Plugins\Goals\Recommendations\RecommendationStore;
use Piwik\Plugins\Goals\Recommendations\ScanAlreadyRunningException;
use Piwik\Request;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Psr\Log\LoggerInterface;

/**
 * @group Goals
 * @group Plugins
 * @group GoalRecommendationsTest
 */
class GoalRecommendationsTest extends IntegrationTestCase
{
    /**
     * @var API
     */
    private $api;

    /**
     * @var int
     */
    private $idSite;

    /**
     * Read lazily by the mocked AIProviderService, so tests can make a provider
     * appear configured from within the test body.
     *
     * @var array<int, array<string, mixed>>
     */
    private static $aiProviderStatuses = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->api = API::getInstance();

        self::$aiProviderStatuses = [];
        $this->idSite = Fixture::createWebsite('2024-01-01 00:00:00');
        Config::getInstance()->FeatureFlags = ['GoalRecommendations_feature' => 'enabled'];
        $this->setAiProcessingCategories([AIProcessingSettings::CATEGORY_NON_ANALYTICS]);
    }

    public function tearDown(): void
    {
        Fixture::resetTranslations();
        parent::tearDown();
    }

    public function testRecommendationApiRequiresFeatureFlag()
    {
        Config::getInstance()->FeatureFlags = ['GoalRecommendations_feature' => 'disabled'];

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('not enabled');

        $this->api->getSavedRecommendedGoals($this->idSite);
    }

    public function testGetSavedRecommendedGoalsReturnsEmptyResultWhenNothingSaved()
    {
        $result = $this->api->getSavedRecommendedGoals($this->idSite);

        $this->assertSame([
            'mode' => null,
            'goals' => [],
            'manualGoals' => [],
            'warnings' => [],
            'useAi' => false,
            'generatedAt' => null,
            'remainingAiScans' => null,
            'providerName' => Piwik::translate('Goals_RecommendAiProviderFallback'),
            'aiAvailability' => 'notConfigured',
            'privacyNote' => Piwik::translate(
                'Goals_RecommendAiToggleHelp',
                Piwik::translate('Goals_RecommendAiProviderFallback')
            ),
        ], $result);
    }

    public function testAiIsNotPermittedUntilNonAnalyticsProcessingIsAllowed()
    {
        self::$aiProviderStatuses = [['isDefault' => true, 'isConfigured' => true]];
        $this->setAiProcessingCategories([AIProcessingSettings::CATEGORY_AGGREGATED_ANALYTICS]);

        $this->assertSame('notPermitted', $this->api->getSavedRecommendedGoals($this->idSite)['aiAvailability']);

        $this->setAiProcessingCategories([AIProcessingSettings::CATEGORY_NON_ANALYTICS]);

        $this->assertSame('available', $this->api->getSavedRecommendedGoals($this->idSite)['aiAvailability']);
    }

    public function testRevokedAiProcessingFallsBackToRuleBasedRecommendations()
    {
        self::$aiProviderStatuses = [['isDefault' => true, 'isConfigured' => true]];
        $this->setAiProcessingCategories([]);

        $aiRecommender = $this->createMock(AiRecommender::class);
        $aiRecommender->expects($this->never())->method('recommend');

        $result = $this->makeRecommendationService($aiRecommender)->getRecommendations($this->idSite, true);

        $this->assertSame('deterministic', $result['mode']);
        $this->assertSame(Piwik::translate('Goals_RecommendationAiNotPermitted'), $result['aiError']);
        $this->assertSame(0, (new RecommendationStore())->countAiScansToday($this->idSite));
    }

    public function testRecommendationsAreListedUnderNonAnalyticsProcessing()
    {
        $features = StaticContainer::get(AIProcessingSettings::class)->getFeaturesByCategory();

        $this->assertSame(
            [Piwik::translate('Goals_GoalRecommendation')],
            array_column($features[AIProcessingSettings::CATEGORY_NON_ANALYTICS], 'name')
        );
    }

    public function testGetSavedRecommendedGoalsReturnsPersistedScan()
    {
        $this->saveScan([$this->makeRecommendation()]);

        $result = $this->api->getSavedRecommendedGoals($this->idSite);

        $this->assertSame('ai', $result['mode']);
        $this->assertTrue($result['useAi']);
        $this->assertIsInt($result['generatedAt']);
        $this->assertGreaterThan(0, $result['generatedAt']);
        $this->assertCount(1, $result['goals']);
        $this->assertSame('Visited contact page', $result['goals'][0]['name']);
        $this->assertCount(1, $result['manualGoals']);
    }

    public function testDismissRecommendedGoalsRemovesSavedScan()
    {
        $this->saveScan([$this->makeRecommendation()]);

        $response = $this->api->dismissRecommendedGoals($this->idSite);

        $this->assertSame(['success' => true], $response);
        $this->assertNull($this->api->getSavedRecommendedGoals($this->idSite)['generatedAt']);
    }

    public function testDismissRecommendedGoalHidesOnlyThatRecommendation()
    {
        $this->saveScan([
            $this->makeRecommendation(),
            $this->makeRecommendation([
                'id' => 'url:pricing',
                'name' => 'Visited pricing page',
                'pattern' => '/pricing',
            ]),
        ]);

        $response = $this->api->dismissRecommendedGoal($this->idSite, 'url:contact');

        $result = $this->api->getSavedRecommendedGoals($this->idSite);

        $this->assertSame(['success' => true], $response);
        $this->assertIsInt($result['generatedAt']);
        $this->assertCount(1, $result['goals']);
        $this->assertSame('Visited pricing page', $result['goals'][0]['name']);
    }

    public function testDismissRecommendedGoalWithUnknownIdChangesNothing()
    {
        $this->saveScan([$this->makeRecommendation()]);

        $response = $this->api->dismissRecommendedGoal($this->idSite, 'url:unknown');

        $this->assertSame(['success' => false], $response);
        $this->assertCount(1, $this->api->getSavedRecommendedGoals($this->idSite)['goals']);
    }

    public function testDismissedRecommendationIsResetByNextScan()
    {
        $this->saveScan([$this->makeRecommendation()]);
        $this->api->dismissRecommendedGoal($this->idSite, 'url:contact');

        // a new scan replaces the saved result, including dismissals
        $this->saveScan([$this->makeRecommendation()]);

        $this->assertCount(1, $this->api->getSavedRecommendedGoals($this->idSite)['goals']);
    }

    public function testDismissingTheLastRecommendationRemovesSavedScan()
    {
        $this->saveScan([$this->makeRecommendation(), $this->makePricingRecommendation()]);

        $this->api->dismissRecommendedGoal($this->idSite, 'url:contact');
        $this->assertIsInt($this->api->getSavedRecommendedGoals($this->idSite)['generatedAt']);

        $response = $this->api->dismissRecommendedGoal($this->idSite, 'url:pricing');

        $this->assertSame(['success' => true], $response);
        $this->assertNull($this->api->getSavedRecommendedGoals($this->idSite)['generatedAt']);
    }

    public function testAddRecommendedGoalsCreatesASingleGoalFromTheSavedScan()
    {
        $this->saveScan([$this->makeRecommendation(), $this->makePricingRecommendation()]);

        $result = $this->api->addRecommendedGoals($this->idSite, ['url:contact']);

        $goals = $this->api->getGoals($this->idSite);
        $this->assertCount(1, $goals);
        $goal = reset($goals);
        $this->assertSame([
            'mode' => 'ai',
            'goals' => [['recommendationId' => 'url:contact', 'idGoal' => (int) $goal['idgoal']]],
        ], $result);
        $this->assertSame('Visited contact page', $goal['name']);
        $this->assertSame('/contact', $goal['pattern']);
        $this->assertSame('Contact page goal', $goal['description']);
    }

    public function testAddRecommendedGoalsCreatesAllRequestedAndSkipsDismissedAndUnknownIds()
    {
        $this->saveScan([
            $this->makeRecommendation(),
            $this->makePricingRecommendation(),
            $this->makeRecommendation(['id' => 'url:jobs', 'name' => 'Visited jobs page', 'pattern' => '/jobs']),
        ]);
        $this->api->dismissRecommendedGoal($this->idSite, 'url:jobs');

        $result = $this->api->addRecommendedGoals($this->idSite, ['url:contact', 'url:pricing', 'url:jobs', 'url:unknown']);

        $this->assertSame(['url:contact', 'url:pricing'], array_column($result['goals'], 'recommendationId'));
        $this->assertSame(
            ['Visited contact page', 'Visited pricing page'],
            array_column($this->api->getGoals($this->idSite), 'name')
        );
    }

    public function testAddRecommendedGoalsRunsAddGoalListenersWithTheRecommendationFlag()
    {
        $this->saveScan([$this->makeRecommendation()]);
        $flags = [];
        Piwik::addAction('API.Goals.addGoal.end', function () use (&$flags): void {
            $flags[] = Request::fromRequest()->getIntegerParameter('createdFromRecommendedGoal', 0);
        });

        $this->api->addRecommendedGoals($this->idSite, ['url:contact']);

        $this->assertSame([1], $flags);
    }

    public function testAddRecommendedGoalsContinuesAfterAGoalFailsValidation()
    {
        $this->saveScan([
            $this->makeRecommendation(['id' => 'visit_duration:abc', 'matchAttribute' => 'visit_duration', 'pattern' => 'abc']),
            $this->makePricingRecommendation(),
        ]);

        $result = $this->api->addRecommendedGoals($this->idSite, ['visit_duration:abc', 'url:pricing']);

        $this->assertSame(['url:pricing'], array_column($result['goals'], 'recommendationId'));
        $this->assertSame(['Visited pricing page'], array_column($this->api->getGoals($this->idSite), 'name'));
    }

    public function testAddRecommendedGoalsIgnoresNonScalarIds()
    {
        $this->saveScan([$this->makeRecommendation()]);

        $result = $this->api->addRecommendedGoals($this->idSite, [['url:contact'], 'url:contact']);

        $this->assertSame(['url:contact'], array_column($result['goals'], 'recommendationId'));
    }

    public function testAddRecommendedGoalsRequiresWriteAccess()
    {
        $this->saveScan([$this->makeRecommendation()]);
        $this->setViewOnlyUser();

        $this->expectException(\Exception::class);

        $this->api->addRecommendedGoals($this->idSite, ['url:contact']);
    }

    public function testDismissRecommendedGoalRequiresWriteAccess()
    {
        $this->setViewOnlyUser();

        $this->expectException(\Exception::class);

        $this->api->dismissRecommendedGoal($this->idSite, 'url:contact');
    }

    public function testGetSavedRecommendedGoalsRequiresWriteAccess()
    {
        $this->setViewOnlyUser();

        $this->expectException(\Exception::class);

        $this->api->getSavedRecommendedGoals($this->idSite);
    }

    public function testRunGoalRecommendationScanRequiresWriteAccess()
    {
        $this->setViewOnlyUser();

        $this->expectException(\Exception::class);

        $this->api->runGoalRecommendationScan($this->idSite);
    }

    public function testGetRecommendationsRejectsConcurrentScansForSameUser()
    {
        $lockBackend = $this->createMock(LockBackend::class);
        $lockBackend->expects($this->once())
            ->method('setIfNotExists')
            ->with($this->anything(), $this->anything(), 60)
            ->willReturn(false);

        $this->expectException(ScanAlreadyRunningException::class);
        $this->expectExceptionCode(429);
        $this->expectExceptionMessage(Piwik::translate('Goals_RecommendScanAlreadyRunning'));

        $this->makeRecommendationService($this->createMock(AiRecommender::class), $lockBackend)
            ->getRecommendations($this->idSite, false);
    }

    public function testGetRecommendationsRejectsConcurrentScansForSameSiteAndReleasesUserLock()
    {
        $lockBackend = $this->createMock(LockBackend::class);
        $lockBackend->expects($this->exactly(2))
            ->method('setIfNotExists')
            ->with($this->anything(), $this->anything(), 60)
            ->willReturnOnConsecutiveCalls(true, false);
        $lockBackend->expects($this->once())
            ->method('deleteIfKeyHasValue')
            ->willReturn(true);

        $this->expectException(ScanAlreadyRunningException::class);

        $this->makeRecommendationService($this->createMock(AiRecommender::class), $lockBackend)
            ->getRecommendations($this->idSite, false);
    }

    public function testGetRecommendationsReleasesBothLocksAfterScan()
    {
        $lockBackend = $this->createMock(LockBackend::class);
        $lockBackend->expects($this->exactly(2))
            ->method('setIfNotExists')
            ->with($this->anything(), $this->anything(), 60)
            ->willReturn(true);
        $lockBackend->expects($this->exactly(2))
            ->method('deleteIfKeyHasValue')
            ->willReturn(true);

        $this->makeRecommendationService($this->createMock(AiRecommender::class), $lockBackend)
            ->getRecommendations($this->idSite, false);
    }

    public function testAiScanQuotaCountsScansPerSiteAndDay()
    {
        $store = new RecommendationStore();

        $this->assertSame(0, $store->countAiScansToday($this->idSite));

        $store->recordAiScan($this->idSite);
        $store->recordAiScan($this->idSite);

        $this->assertSame(2, $store->countAiScansToday($this->idSite));
        $this->assertSame(0, $store->countAiScansToday($this->idSite + 1));
    }

    public function testDeletingSiteGoalsRemovesSavedScanAndQuotaCounter()
    {
        $this->saveScan([$this->makeRecommendation()]);
        $store = new RecommendationStore();
        $store->recordAiScan($this->idSite);

        (new \Piwik\Plugins\Goals\Goals())->deleteSiteGoals($this->idSite);

        $this->assertNull($store->get($this->idSite));
        $this->assertSame(0, $store->countAiScansToday($this->idSite));
    }

    public function testAiScanQuotaResetsOnANewDay()
    {
        Option::set('Goals.aiScanQuota.' . $this->idSite, json_encode([
            'date' => Date::now()->subDay(1)->toString(),
            'count' => 3,
        ]));

        $this->assertSame(0, (new RecommendationStore())->countAiScansToday($this->idSite));
    }

    public function testGetRecommendationsSkipsAiWhenDailyScanLimitIsReached()
    {
        Config::getInstance()->Goals = ['recommendation_ai_daily_scan_limit' => 2];

        $store = new RecommendationStore();
        $store->recordAiScan($this->idSite);
        $store->recordAiScan($this->idSite);

        $aiRecommender = $this->createMock(AiRecommender::class);
        $aiRecommender->expects($this->never())->method('recommend');

        $result = $this->makeRecommendationService($aiRecommender)->getRecommendations($this->idSite, true);

        $this->assertSame('deterministic', $result['mode']);
        $this->assertSame(Piwik::translate('Goals_RecommendationAiDailyLimitReached', 2), $result['aiError']);
        $this->assertSame(0, $result['remainingAiScans']);
        $this->assertSame(2, $store->countAiScansToday($this->idSite));
    }

    public function testGetRecommendationsDoesNotConsumeQuotaWhenAiIsUnavailable()
    {
        Config::getInstance()->Goals = ['recommendation_ai_daily_scan_limit' => 2];

        $result = $this->makeRecommendationService($this->createMock(AiRecommender::class))
            ->getRecommendations($this->idSite, true);

        // no AI provider is configured in tests, so the scan falls back without spending quota
        $this->assertSame(Piwik::translate('Goals_RecommendationAiUnavailable'), $result['aiError']);
        $this->assertSame(2, $result['remainingAiScans']);
        $this->assertSame(0, (new RecommendationStore())->countAiScansToday($this->idSite));
    }

    public function testAiSetupErrorShowsProviderMessageToSuperusersAndConsumesNoQuota()
    {
        self::$aiProviderStatuses = [['isDefault' => true, 'isConfigured' => true]];

        $aiRecommender = $this->createMock(AiRecommender::class);
        $aiRecommender->method('recommend')
            ->willThrowException(
                new AIProviderClientException('OpenAI rejected the API key. Check the key and try again.')
            );

        $result = $this->makeRecommendationService($aiRecommender)->getRecommendations($this->idSite, true);

        $this->assertSame('deterministic', $result['mode']);
        $this->assertSame('OpenAI rejected the API key. Check the key and try again.', $result['aiError']);
        $this->assertSame(0, (new RecommendationStore())->countAiScansToday($this->idSite));
    }

    public function testAiSetupErrorShowsGenericMessageToNonSuperusers()
    {
        self::$aiProviderStatuses = [['isDefault' => true, 'isConfigured' => true]];
        $this->setWriteUser();

        $aiRecommender = $this->createMock(AiRecommender::class);
        $aiRecommender->method('recommend')
            ->willThrowException(
                new AIProviderClientException('OpenAI rejected the API key. Check the key and try again.')
            );

        $result = $this->makeRecommendationService($aiRecommender)->getRecommendations($this->idSite, true);

        $this->assertSame('deterministic', $result['mode']);
        $this->assertSame(Piwik::translate('Goals_RecommendationAiProviderIssue'), $result['aiError']);
    }

    public function testAiUsageLimitShowsTheLimitMessageToNonSuperusersAndConsumesNoQuota()
    {
        self::$aiProviderStatuses = [['isDefault' => true, 'isConfigured' => true]];
        $this->setWriteUser();

        $aiRecommender = $this->createMock(AiRecommender::class);
        $aiRecommender->method('recommend')
            ->willThrowException(new AIQuotaExceededException('The AI usage limit has been reached.', new AIRequestDecision()));

        Fixture::loadAllTranslations();
        try {
            $result = $this->makeRecommendationService($aiRecommender)->getRecommendations($this->idSite, true);
        } finally {
            Fixture::resetTranslations();
        }

        $this->assertSame('deterministic', $result['mode']);
        $this->assertSame(
            'The AI usage limit has been reached. Rule-based suggestions are shown instead.',
            $result['aiError']
        );
        $this->assertSame(0, (new RecommendationStore())->countAiScansToday($this->idSite));
    }

    public function testAiTransientErrorShowsRawMessageToSuperusers()
    {
        self::$aiProviderStatuses = [['isDefault' => true, 'isConfigured' => true]];

        $aiRecommender = $this->createMock(AiRecommender::class);
        $aiRecommender->method('recommend')
            ->willThrowException(new \RuntimeException('Could not connect to OpenAI.'));

        $result = $this->makeRecommendationService($aiRecommender)->getRecommendations($this->idSite, true);

        $this->assertSame('Could not connect to OpenAI.', $result['aiError']);
    }

    public function testAiTransientErrorShowsGenericMessageToNonSuperusers()
    {
        self::$aiProviderStatuses = [['isDefault' => true, 'isConfigured' => true]];
        $this->setWriteUser();

        $aiRecommender = $this->createMock(AiRecommender::class);
        $aiRecommender->method('recommend')
            ->willThrowException(new \RuntimeException('Could not connect to OpenAI.'));

        $result = $this->makeRecommendationService($aiRecommender)->getRecommendations($this->idSite, true);

        $this->assertSame(Piwik::translate('Goals_RecommendationAiRequestFailed'), $result['aiError']);
    }

    public function testAiServerErrorHidesProviderResponseFromNonSuperusers()
    {
        self::$aiProviderStatuses = [['isDefault' => true, 'isConfigured' => true]];
        $this->setWriteUser();

        $aiRecommender = $this->createMock(AiRecommender::class);
        $aiRecommender->method('recommend')
            ->willThrowException(new AIProviderServerException('OpenAI request failed: raw provider response body.'));

        $result = $this->makeRecommendationService($aiRecommender)->getRecommendations($this->idSite, true);

        $this->assertSame(Piwik::translate('Goals_RecommendationAiRequestFailed'), $result['aiError']);
    }

    /** @dataProvider getFailedScanScenarios */
    public function testFailedScanLogsReason(array $response, ?\Exception $exception, bool $internetEnabled, string $expectedReason, string $expectedCode): void
    {
        Config::getInstance()->General['enable_internet_features'] = (int) $internetEnabled;
        $validator = $this->createMock(\Piwik\Http\EgressHostValidator::class);
        $validator->method('resolveTarget')->willReturn(['example.org', '93.184.216.34']);
        StaticContainer::getContainer()->set(\Piwik\Http\EgressHostValidator::class, $validator);
        Piwik::addAction('Http.sendHttpRequest', function ($url, $params, &$body, &$status, &$headers) use ($response, $exception): void {
            if ($exception !== null) {
                throw $exception;
            }
            $body = $response['data'];
            $status = $response['status'];
            $headers = $response['headers'];
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'Goals recommendations: scan failed for site {idSite}: {reason}',
            ['idSite' => $this->idSite, 'reason' => $expectedReason]
        );
        StaticContainer::getContainer()->set(LoggerInterface::class, $logger);

        $result = $this->makeRecommendationService(
            $this->createMock(AiRecommender::class),
            null,
            new HomepageAnalyzer()
        )->getRecommendations($this->idSite, false);

        // This is the condition Cloud's scanned KPI uses to report "failed".
        $this->assertNull($result['generatedAt']);
        $this->assertSame([], $result['goals']);
        $this->assertSame($expectedCode, $result['failureReason']);
    }

    public function getFailedScanScenarios(): array
    {
        $ok = ['status' => 200, 'headers' => [], 'data' => '<html></html>'];

        return [
            'internet disabled' => [$ok, null, false, 'Internet features are disabled.', 'internet_disabled'],
            'bot protection' => [array_merge($ok, ['status' => 403]), null, true, 'The homepage returned HTTP 403.', 'blocked'],
            'server error' => [array_merge($ok, ['status' => 500]), null, true, 'The homepage returned HTTP 500.', 'http_error'],
            'non HTML' => [array_merge($ok, ['headers' => ['Content-Type' => 'application/json']]), null, true, 'The homepage returned non-HTML content (HTTP 200).', 'non_html'],
            'empty body' => [array_merge($ok, ['data' => '']), null, true, 'The homepage returned an empty body (HTTP 200).', 'empty_body'],
            'egress blocked' => [
                $ok, new \Piwik\Http\EgressBlockedException('Refusing to fetch: host could not be resolved.'), true,
                'Homepage request refused: Piwik\\Http\\EgressBlockedException: Refusing to fetch: host could not be resolved.',
                'egress_blocked',
            ],
            'timeout' => [$ok, new \Exception('curl_exec: Operation timed out'), true, 'Homepage request failed: Exception: curl_exec: Operation timed out', 'transport_error'],
            'sensitive URL and newline' => [
                $ok, new \Exception("Failed fetching https://user:password@example.org/private?token=secret\nTry again"), true,
                'Homepage request failed: Exception: Failed fetching [redacted URL] Try again',
                'transport_error',
            ],
        ];
    }

    /**
     * @dataProvider getThinResultScenarios
     */
    public function testGetRecommendationsExplainsThinResultsWithOneWarning(?array $analysis, int $goalCount, ?string $expectedType): void
    {
        $goals = [];
        for ($i = 0; $i < $goalCount; $i++) {
            $goals[] = ['name' => 'Goal ' . $i, 'matchAttribute' => 'url', 'pattern' => '/page-' . $i, 'patternType' => 'contains'];
        }
        $analyzer = $this->createMock(HomepageAnalyzer::class);
        $analyzer->method('analyze')->willReturn($analysis);
        $analyzer->method('getLastCrawlStats')->willReturn(
            $analysis['crawl'] ?? ['blockedPages' => 1, 'failedFetches' => 0, 'clientSideRenderedPages' => 0, 'deadlineReached' => false]
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($analysis === null ? $this->once() : $this->never())->method('warning');
        StaticContainer::getContainer()->set(LoggerInterface::class, $logger);
        $deterministic = $this->createMock(DeterministicRecommender::class);
        $deterministic->method('recommend')->willReturn($goals);
        $manual = $this->createMock(ManualSuggestionRecommender::class);
        $manual->method('recommend')->willReturn([]);
        $service = new GoalRecommendationService(
            $analyzer,
            $deterministic,
            $manual,
            new RecommendationStore(),
            StaticContainer::get(LockFactory::class),
            $this->createMock(AiRecommender::class)
        );

        $result = $service->getRecommendations($this->idSite, false);

        $this->assertSame($analysis === null ? 'unknown' : null, $result['failureReason']);
        $this->assertCount($expectedType === null ? 0 : 1, $result['warnings']);
        if ($expectedType !== null) {
            $this->assertSame($expectedType, $result['warnings'][0]['type']);
            $this->assertSame(
                Piwik::translate('Goals_RecommendScan' . ucfirst($expectedType), [(string) ($analysis['pagesCrawled'] ?? 0)]),
                $result['warnings'][0]['message']
            );
            // the warning is part of the saved scan, so it survives a reload (a refused homepage saves nothing)
            $this->assertSame(
                $analysis === null ? [] : $result['warnings'],
                $service->getSavedRecommendations($this->idSite)['warnings']
            );
        }
    }

    public function getThinResultScenarios(): array
    {
        $clean = ['url' => 'https://example.org', 'pagesCrawled' => 40, 'crawl' => ['blockedPages' => 0, 'failedFetches' => 1, 'clientSideRenderedPages' => 0, 'deadlineReached' => false]];

        return [
            'enough goals, nothing to explain' => [$clean, 5, null],
            'bot protection on a thin result' => [array_merge($clean, ['crawl' => ['blockedPages' => 4, 'failedFetches' => 0, 'clientSideRenderedPages' => 0, 'deadlineReached' => false]]), 2, 'blocked'],
            'bot protection with enough goals is not worth a banner' => [array_merge($clean, ['crawl' => ['blockedPages' => 4, 'failedFetches' => 0, 'clientSideRenderedPages' => 0, 'deadlineReached' => false]]), 4, null],
            'pages rendered in the browser' => [array_merge($clean, ['pagesCrawled' => 25, 'crawl' => ['blockedPages' => 0, 'failedFetches' => 0, 'clientSideRenderedPages' => 12, 'deadlineReached' => false]]), 2, 'partialRead'],
            'browser rendered site with plenty of goals still gets the note' => [array_merge($clean, ['pagesCrawled' => 25, 'crawl' => ['blockedPages' => 0, 'failedFetches' => 0, 'clientSideRenderedPages' => 12, 'deadlineReached' => false]]), 8, 'partialRead'],
            'homepage rendered in the browser, subpages fine' => [array_merge($clean, ['pagesCrawled' => 25, 'crawl' => ['blockedPages' => 0, 'failedFetches' => 0, 'clientSideRenderedPages' => 1, 'homepageClientSideRendered' => true, 'deadlineReached' => false]]), 3, 'partialRead'],
            'time budget ran out early' => [array_merge($clean, ['pagesCrawled' => 4, 'crawl' => ['blockedPages' => 0, 'failedFetches' => 0, 'clientSideRenderedPages' => 0, 'deadlineReached' => true]]), 1, 'stoppedEarly'],
            'most fetches failed' => [array_merge($clean, ['pagesCrawled' => 6, 'crawl' => ['blockedPages' => 0, 'failedFetches' => 9, 'clientSideRenderedPages' => 0, 'deadlineReached' => false]]), 2, 'stoppedEarly'],
            'clean crawl, site has little to track' => [$clean, 2, 'fewConversions'],
            'clean crawl with three goals needs no excuse' => [$clean, 3, null],
            'homepage itself refused' => [null, 0, 'blocked'],
        ];
    }

    public function testDeterministicRecommendationWithLongHostCanBeCreated()
    {
        Fixture::loadAllTranslations();
        $host = 'donations.very-long-subdomain-for-testing.example.org';
        $goals = (new DeterministicRecommender())->recommend([
            'url' => 'https://www.example.com/',
            'pagesCrawled' => 10,
            'externalLinks' => [[
                'host' => $host,
                'href' => 'https://' . $host . '/',
                'labels' => ['Become a sponsor'],
                'sourcePages' => ['https://www.example.com/', 'https://www.example.com/about'],
                'examples' => ['https://' . $host . '/'],
                'count' => 2,
            ]],
        ]);
        $goal = $goals[array_search($host, array_column($goals, 'pattern'), true)];

        $this->assertSame(50, mb_strlen($goal['name']));
        $this->assertStringEndsWith('…', $goal['name']);

        $idGoal = $this->api->addGoal($this->idSite, $goal['name'], $goal['matchAttribute'], $goal['pattern'], $goal['patternType']);
        $this->assertGreaterThan(0, $idGoal);
    }

    private function makeRecommendationService(
        AiRecommender $aiRecommender,
        ?LockBackend $lockBackend = null,
        ?HomepageAnalyzer $analyzer = null
    ): GoalRecommendationService {
        if ($analyzer === null) {
            $analyzer = $this->createMock(HomepageAnalyzer::class);
            $analyzer->method('analyze')->willReturn(['url' => 'https://example.org']);
        }

        $deterministic = $this->createMock(DeterministicRecommender::class);
        $deterministic->method('recommend')->willReturn([]);

        $manual = $this->createMock(ManualSuggestionRecommender::class);
        $manual->method('recommend')->willReturn([]);

        return new GoalRecommendationService(
            $analyzer,
            $deterministic,
            $manual,
            new RecommendationStore(),
            $lockBackend ? new LockFactory($lockBackend) : StaticContainer::get(LockFactory::class),
            $aiRecommender
        );
    }

    /**
     * @param array<int, array<string, mixed>> $goals
     */
    private function saveScan(array $goals): void
    {
        (new RecommendationStore())->save(
            $this->idSite,
            true,
            'ai',
            $goals,
            [['name' => 'Submitted a form', 'howTo' => 'Track a form submit event.', 'category' => 'event']]
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function makeRecommendation(array $overrides = []): array
    {
        return array_merge([
            'id' => 'url:contact',
            'name' => 'Visited contact page',
            'matchAttribute' => 'url',
            'pattern' => '/contact',
            'patternType' => 'contains',
            'caseSensitive' => false,
            'allowMultipleConversionsPerVisit' => false,
            'revenue' => 0,
            'useEventValueAsRevenue' => false,
            'reason' => 'Visitors reaching the contact page indicate high intent.',
            'description' => 'Contact page goal',
            'source' => 'ai',
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function makePricingRecommendation(): array
    {
        return $this->makeRecommendation(['id' => 'url:pricing', 'name' => 'Visited pricing page', 'pattern' => '/pricing']);
    }

    /**
     * @param list<string> $categories
     */
    private function setAiProcessingCategories(array $categories): void
    {
        StaticContainer::get(AIProcessingSettings::class)->setEnabledCategories($categories);
    }

    private function setViewOnlyUser(): void
    {
        FakeAccess::$superUser = false;
        FakeAccess::$idSitesView = [$this->idSite];
        FakeAccess::$idSitesWrite = [];
        FakeAccess::$idSitesAdmin = [];
        FakeAccess::$identity = 'aViewUser';
    }

    private function setWriteUser(): void
    {
        FakeAccess::$superUser = false;
        FakeAccess::$idSitesView = [];
        FakeAccess::$idSitesWrite = [$this->idSite];
        FakeAccess::$idSitesAdmin = [];
        FakeAccess::$identity = 'aWriteUser';
    }

    public function provideContainerConfig()
    {
        $providerService = $this->getMockBuilder(\Piwik\Plugins\AIProviders\AIProviderService::class)
            ->disableOriginalConstructor()
            ->getMock();
        $providerService->method('getAvailableProviderStatuses')
            ->willReturnCallback(function () {
                return self::$aiProviderStatuses;
            });
        // like the real service when no provider is configured, so the
        // provider name falls back to the translated placeholder
        $providerService->method('getDefaultProvider')
            ->willThrowException(new \InvalidArgumentException('No provider configured.'));

        return [
            'Piwik\Access' => new FakeAccess(),
            'Piwik\Plugins\AIProviders\AIProviderService' => $providerService,
        ];
    }
}
