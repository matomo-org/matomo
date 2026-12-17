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
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\InMemoryMetricResults;

/**
 * @group Feedback
 * @group Survey
 */
class MetricResultsTest extends TestCase
{
    // 2027-03-31 12:00:00 UTC
    private const NOW = 1806494400;

    private InMemoryCampaignStore $store;
    private InMemoryMetricResults $results;

    public function setUp(): void
    {
        parent::setUp();

        Date::$now = self::NOW;
        $this->store = new InMemoryCampaignStore(new CampaignParser());
        $this->results = new InMemoryMetricResults($this->store);
    }

    public function tearDown(): void
    {
        Date::$now = null;

        parent::tearDown();
    }

    public function testNothingIsKnownBeforeTheListIsStored(): void
    {
        $this->results->save(['a' => true], self::NOW);

        $this->assertNull($this->results->getResults()['a'] ?? null);
    }

    public function testResultsForTheStoredListAreReturned(): void
    {
        $this->store->saveEmpty();
        $this->results->save(['a' => true, 'b' => false, '123' => true], self::NOW);

        $this->assertTrue($this->results->getResults()['a'] ?? null);
        $this->assertFalse($this->results->getResults()['b'] ?? null);
        $this->assertTrue($this->results->getResults()['123'] ?? null);
        $this->assertNull($this->results->getResults()['c'] ?? null);
        $this->assertSame(['a' => true, 'b' => false, 123 => true], $this->results->getResults());
    }

    public function testEntriesThatAreNotBooleansAreLeftOut(): void
    {
        $this->store->saveEmpty();
        $this->results->option = '{"refreshedAt": ' . self::NOW . ', "results": {"a": true, "b": 1, "c": "true", "d": null, "e": false}}';

        $this->assertSame(['a' => true, 'e' => false], $this->results->getResults());
    }

    public function testResultsOfAnEarlierListAreNotServed(): void
    {
        $this->store->saveEmpty();
        $this->results->save(['a' => true], self::NOW);

        Date::$now = self::NOW + 86400;
        $this->store->saveEmpty();

        $this->assertNull($this->results->getResults()['a'] ?? null);
    }

    /**
     * @dataProvider getInvalidOptions
     */
    public function testAnInvalidOptionReadsAsUnknown(string $option): void
    {
        $this->store->saveEmpty();
        $this->results->option = $option;

        $this->assertNull($this->results->getResults()['a'] ?? null);
        $this->assertSame([], $this->results->getResults());
    }

    public function getInvalidOptions(): iterable
    {
        yield 'not JSON' => ['{'];
        yield 'no refreshedAt' => ['{"results": {"a": true}}'];
        yield 'refreshedAt as string' => ['{"refreshedAt": "' . self::NOW . '", "results": {"a": true}}'];
        yield 'no results' => ['{"refreshedAt": ' . self::NOW . '}'];
        yield 'result not a boolean' => ['{"refreshedAt": ' . self::NOW . ', "results": {"a": 1}}'];
    }

    public function testNoEvaluationIsNeededBeforeTheListIsStored(): void
    {
        $this->assertFalse($this->results->needsEvaluation());
    }

    public function testAListWithoutResultsNeedsEvaluation(): void
    {
        $this->store->saveEmpty();
        $this->assertTrue($this->results->needsEvaluation());

        $this->results->save([], self::NOW - 60);
        $this->assertTrue($this->results->needsEvaluation());

        $this->results->save([], self::NOW);
        $this->assertFalse($this->results->needsEvaluation());
    }

    public function testAnUnfinishedEvaluationWithMalformedRetryStateIsEvaluatedAgain(): void
    {
        $this->store->saveEmpty();
        $this->results->option = (string) json_encode(['refreshedAt' => self::NOW, 'results' => null, 'startedAt' => 'x', 'attempts' => null]);
        $this->assertTrue($this->results->needsEvaluation());

        $this->results->start(self::NOW);
        $this->assertFalse($this->results->needsEvaluation());
    }

    public function testResultsWithAnEntryThisClassDidNotWriteAreEvaluatedAgain(): void
    {
        $this->store->saveEmpty();
        $this->results->option = (string) json_encode(['refreshedAt' => self::NOW, 'results' => ['a' => true, 'b' => 'yes']]);

        $this->assertTrue($this->results->needsEvaluation());
    }

    public function testAnEvaluationStartedPartwayIntoAnHourIsRetriedByTheNextHourlyRun(): void
    {
        $this->store->saveEmpty();
        Date::$now = self::NOW + 20;
        $this->results->start(self::NOW);

        Date::$now = self::NOW + 3600 + 5;
        $this->assertTrue($this->results->needsEvaluation());
    }

    public function testAStartedEvaluationHasNoResultsAndIsRetriedAfterTheDelayAtMostMaxAttemptsTimes(): void
    {
        $this->store->saveEmpty();
        $this->results->save(['a' => true], self::NOW);

        for ($attempt = 1; $attempt <= InMemoryMetricResults::MAX_ATTEMPTS; $attempt++) {
            $this->results->start(self::NOW);
            $this->assertSame([], $this->results->getResults());
            $this->assertFalse($this->results->needsEvaluation());

            Date::$now += InMemoryMetricResults::RETRY_AFTER_SECONDS - 1;
            $this->assertFalse($this->results->needsEvaluation());

            Date::$now += 1;
            $this->assertSame($attempt < InMemoryMetricResults::MAX_ATTEMPTS, $this->results->needsEvaluation());
        }
    }

    public function testAttemptsAreCountedPerList(): void
    {
        $this->store->saveEmpty();
        $this->results->start(self::NOW - 60);
        $this->results->start(self::NOW - 60);
        $this->results->start(self::NOW);

        $this->assertSame(1, json_decode((string) $this->results->option, true)['attempts']);
    }
}
