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
use Piwik\Log\LoggerInterface;
use Piwik\Log\NullLogger;
use Piwik\Plugins\Feedback\Survey\CampaignParser;
use Piwik\Plugins\Feedback\Survey\CampaignStore;
use Piwik\Plugins\Feedback\Survey\MetricEvaluator;
use Piwik\Plugins\Feedback\Survey\MetricRule;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\InMemoryCampaignStore;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\InMemoryMetricResults;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\TestCohort;

/**
 * @group Feedback
 * @group Survey
 */
class MetricEvaluatorTest extends TestCase
{
    // 2027-03-31 12:00:00 UTC
    private const NOW = 1806494400;

    private InMemoryCampaignStore $store;
    private InMemoryMetricResults $results;

    /**
     * @var array<string, float|null> totals the stub returns by metric
     */
    private array $totals = [];

    /**
     * @var string[] total keys the stub was asked for
     */
    private array $reads = [];

    public function setUp(): void
    {
        parent::setUp();

        Date::$now = self::NOW;
        $this->store = new InMemoryCampaignStore(new CampaignParser());
        $this->results = new InMemoryMetricResults($this->store);
        $this->totals = ['nb_visits' => 1000.0, 'nb_actions' => 5000.0, 'Actions_nb_pageviews' => null];
        $this->reads = [];
    }

    public function tearDown(): void
    {
        Date::$now = null;

        parent::tearDown();
    }

    public function testNothingIsEvaluatedBeforeAListIsStored(): void
    {
        $this->createEvaluator()->evaluate();

        $this->assertNull($this->results->option);
        $this->assertSame([], $this->reads);
    }

    public function testEachCampaignWithRulesGetsAResult(): void
    {
        $this->storeCampaigns([
            $this->campaign('above', [$this->rule('nb_visits', 1000)]),
            $this->campaign('below', [$this->rule('nb_visits', 1000.5)]),
            $this->campaign('all-match', [$this->rule('nb_visits', 10), $this->rule('nb_actions', 5000)]),
            $this->campaign('one-fails', [$this->rule('nb_visits', 10), $this->rule('nb_actions', 5001)]),
            $this->campaign('no-data', [$this->rule('nb_pageviews', 0)]),
            $this->campaign('no-rules'),
            $this->campaign('empty-rules', []),
        ]);

        $this->createEvaluator()->evaluate();

        $this->assertResults([
            'above' => true,
            'below' => false,
            'all-match' => true,
            'one-fails' => false,
            'no-data' => false,
            'no-rules' => null,
            'empty-rules' => null,
        ]);
    }

    public function testATotalIsReadOncePerEvaluation(): void
    {
        $this->storeCampaigns([
            $this->campaign('a', [$this->rule('nb_visits', 10)]),
            $this->campaign('b', [$this->rule('nb_visits', 20), $this->rule('nb_visits', 30, 'week')]),
        ]);

        $evaluator = $this->createEvaluator();
        $evaluator->evaluate();

        $this->assertSame(['nb_visits|day|previous7', 'nb_visits|week|previous7'], $this->reads);

        $evaluator->evaluate();
        $this->assertCount(4, $this->reads);
    }

    /**
     * @dataProvider getMalformedRules
     * @param mixed $rules
     */
    public function testMalformedRulesDoNotMatch($rules): void
    {
        $this->storeCampaigns([$this->campaign('a', $rules)]);

        $this->createEvaluator()->evaluate();

        $this->assertResults(['a' => false]);
    }

    public function getMalformedRules(): iterable
    {
        $rule = ['metric' => 'nb_visits', 'period' => 'day', 'date' => 'previous7', 'min' => 1];

        yield 'a string' => ['nb_visits'];
        yield 'a single rule' => [$rule];
        yield 'an invalid rule next to a valid one' => [[$rule, ['metric' => 'nb_uniq_visitors'] + $rule]];
        yield 'too many rules' => [array_fill(0, 11, $rule)];
    }

    public function testCampaignsOutsideTheCohortAreNotRead(): void
    {
        $this->storeCampaigns([$this->campaign('a', [$this->rule('nb_visits', 1)], 0)]);

        $this->createEvaluator()->evaluate();

        $this->assertResults(['a' => false]);
        $this->assertSame([], $this->reads);
    }

    public function testAFailureLeavesNoResultForTheListAndIsLogged(): void
    {
        $store = new class (new CampaignParser()) extends CampaignStore {
            public function getRefreshedAt(): ?int
            {
                return 1806494400;
            }

            public function getCampaigns(): array
            {
                throw new \RuntimeException('broken');
            }
        };
        $results = new InMemoryMetricResults($store);
        // results of an earlier list refreshed within the same second
        $results->save(['a' => true], 1806494400);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $evaluator = new MetricEvaluator($store, $results, new TestCohort(), $logger);
        $evaluator->evaluate();

        $this->assertSame([], $results->getResults());
    }

    public function testResultsAreBoundToTheEvaluatedList(): void
    {
        $this->storeCampaigns([$this->campaign('a', [$this->rule('nb_visits', 1)])]);
        $this->createEvaluator()->evaluate();
        $this->assertResults(['a' => true]);

        Date::$now = self::NOW + 60;
        $this->storeCampaigns([$this->campaign('a', [$this->rule('nb_visits', 1)])]);

        $this->assertResults(['a' => null]);
    }

    private function createEvaluator(): MetricEvaluator
    {
        $test = $this;

        return new class ($this->store, $this->results, new TestCohort(), new NullLogger(), $test) extends MetricEvaluator {
            private MetricEvaluatorTest $test;

            public function __construct(CampaignStore $store, InMemoryMetricResults $results, TestCohort $cohort, LoggerInterface $logger, MetricEvaluatorTest $test)
            {
                parent::__construct($store, $results, $cohort, $logger);
                $this->test = $test;
            }

            protected function readTotal(MetricRule $rule): ?float
            {
                return $this->test->readTotal($rule);
            }
        };
    }

    /**
     * Called by the evaluator's stub.
     */
    public function readTotal(MetricRule $rule): ?float
    {
        $this->reads[] = $rule->getTotalKey();

        return $this->totals[$rule->getRecordName()] ?? null;
    }

    /**
     * @param array<string, bool|null> $expected
     */
    private function assertResults(array $expected): void
    {
        foreach ($expected as $id => $result) {
            $this->assertSame($result, $this->results->getResults()[$id] ?? null, $id);
        }
    }

    /**
     * @param list<array<string, mixed>> $campaigns
     */
    private function storeCampaigns(array $campaigns): void
    {
        $this->store->save(['campaigns' => $campaigns, 'invitationIntervalMonths' => 12]);
    }

    /**
     * @param mixed $metrics
     * @return array<string, mixed>
     */
    private function campaign(string $id, $metrics = null, int $percentage = 100): array
    {
        $campaign = [
            'id' => $id,
            'enabled' => true,
            'endDate' => '2027-12-31',
            'surveyUrl' => 'https://example-survey-tool.com/s/' . $id,
            'percentage' => $percentage,
        ];
        if (null !== $metrics) {
            $campaign['metrics'] = $metrics;
        }

        return $campaign;
    }

    /**
     * @param int|float $min
     * @return array<string, mixed>
     */
    private function rule(string $metric, $min, string $period = 'day'): array
    {
        return ['metric' => $metric, 'period' => $period, 'date' => 'previous7', 'min' => $min];
    }
}
