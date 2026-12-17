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
use Piwik\CliMulti\CliPhp;
use Piwik\Date;
use Piwik\Plugins\Feedback\Survey\CampaignParser;
use Piwik\Log\NullLogger;
use Piwik\Plugins\Feedback\Survey\CampaignRefresher;
use Piwik\Plugins\Feedback\Survey\MetricEvaluator;
use Piwik\Plugins\Feedback\Survey\MetricResults;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\InMemoryCampaignStore;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\InMemoryMetricResults;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\TestRefreshScheduler;

/**
 * @group Feedback
 * @group Survey
 */
class RefreshSchedulerTest extends TestCase
{
    // 2027-03-31 05:00:00 UTC
    private const FIVE_AM = 1806469200;

    private const HOUR = 3600;

    private const DAY = 86400;

    private InMemoryCampaignStore $store;

    /**
     * @var CampaignRefresher&MockObject
     */
    private $refresher;

    private TestRefreshScheduler $scheduler;

    /**
     * Refreshes made in the scheduled run itself.
     */
    private int $refreshes = 0;

    /**
     * Refreshes spawned in the background that completed.
     */
    private int $spawnedRefreshes = 0;

    private InMemoryMetricResults $results;

    /**
     * @var MetricEvaluator&MockObject
     */
    private $evaluator;

    /**
     * Metric evaluations run by the scheduler itself, not by a refresh.
     */
    private int $evaluations = 0;

    private bool $evaluationsFinish = true;

    public function setUp(): void
    {
        parent::setUp();

        Date::$now = self::FIVE_AM;
        $this->store = new InMemoryCampaignStore(new CampaignParser());
        $this->refresher = $this->createMock(CampaignRefresher::class);
        $this->refresher->method('refresh')->willReturnCallback(function () {
            $this->refreshes++;
            $this->store->saveEmpty();

            return true;
        });
        $this->results = new InMemoryMetricResults($this->store);
        $this->evaluator = $this->createMock(MetricEvaluator::class);
        $this->evaluator->method('evaluate')->with(true)->willReturnCallback(function () {
            $this->evaluations++;
            $this->results->start((int) $this->store->getRefreshedAt());
            if ($this->evaluationsFinish) {
                $this->results->save([], (int) $this->store->getRefreshedAt());
            }
        });
        $cliPhp = $this->createMock(CliPhp::class);
        $cliPhp->method('findPhpBinary')->willReturn('/usr/bin/php');
        $this->scheduler = new TestRefreshScheduler($this->store, $this->refresher, $this->results, $this->evaluator, $cliPhp, new NullLogger());
        $this->scheduler->refreshHour = '5';
        $this->scheduler->onSpawn = function () {
            $this->spawnedRefreshes++;
            $this->store->saveEmpty();
        };
    }

    public function tearDown(): void
    {
        Date::$now = null;
        unset($GLOBALS['CONFIG_INI_PATH_RESOLVER'], $_SERVER['HTTP_HOST']);

        parent::tearDown();
    }

    public function testTheRefreshHourIsChosenAtRandomOnceAndKept(): void
    {
        $this->scheduler->refreshHour = null;
        $this->scheduler->randomHour = 17;

        $this->assertSame(17, $this->scheduler->getRefreshHour());
        $this->scheduler->randomHour = 3;
        $this->assertSame(17, $this->scheduler->getRefreshHour());
        $this->assertSame(1, $this->scheduler->randomHourRequests);
    }

    /**
     * @dataProvider getInvalidStoredHours
     */
    public function testAnInvalidStoredHourIsChosenAgain(string $stored): void
    {
        $this->scheduler->refreshHour = $stored;
        $this->scheduler->randomHour = 8;

        $this->assertSame(8, $this->scheduler->getRefreshHour());
        $this->assertSame('8', $this->scheduler->refreshHour);
    }

    public static function getInvalidStoredHours(): iterable
    {
        yield 'above 23' => ['24'];
        yield 'negative' => ['-1'];
        yield 'not a number' => ['abc'];
        yield 'empty' => [''];
        yield 'a fraction' => ['5.5'];
    }

    public function testAStoredMidnightIsKept(): void
    {
        $this->scheduler->refreshHour = '0';

        $this->assertSame(0, $this->scheduler->getRefreshHour());
        $this->assertSame(0, $this->scheduler->randomHourRequests);
    }

    public function testTheRefreshIsSpawnedAtOnceWithoutWaiting(): void
    {
        $this->scheduler->check();

        $this->assertCount(1, $this->scheduler->commands);
        $this->assertStringStartsWith('/usr/bin/php ', $this->scheduler->commands[0]);
        $this->assertStringEndsWith(' feedback:refresh-survey-campaigns > /dev/null 2>&1 &', $this->scheduler->commands[0]);
        $this->assertStringNotContainsString('sleep', $this->scheduler->commands[0]);
        $this->assertSame(0, $this->refreshes);
    }

    public function testAnInstallWithAPerHostnameConfigPassesItsHostnameToTheSpawnedRefresh(): void
    {
        $GLOBALS['CONFIG_INI_PATH_RESOLVER'] = function () {
            return PIWIK_USER_PATH . '/config/analytics.example.com.config.ini.php';
        };
        $_SERVER['HTTP_HOST'] = 'analytics.example.com';

        $this->scheduler->check();

        $this->assertStringContainsString(
            " --matomo-domain='analytics.example.com' feedback:refresh-survey-campaigns ",
            $this->scheduler->commands[0]
        );
    }

    public function testAnInstallWithTheDefaultConfigPassesNoHostname(): void
    {
        $GLOBALS['CONFIG_INI_PATH_RESOLVER'] = function () {
            return PIWIK_USER_PATH . '/config/config.ini.php';
        };
        $_SERVER['HTTP_HOST'] = 'analytics.example.com';

        $this->scheduler->check();

        $this->assertStringNotContainsString('--matomo-domain', $this->scheduler->commands[0]);
    }

    public function testAMissingListIsRefreshedOnlyInTheOwnHour(): void
    {
        Date::$now = self::FIVE_AM - self::HOUR;
        $this->scheduler->check();
        $this->assertSame([], $this->scheduler->commands);

        Date::$now = self::FIVE_AM + self::HOUR - 1;
        $this->scheduler->check();
        $this->assertSame(1, $this->spawnedRefreshes);
    }

    public function testTheListIsRefreshedOnceADayInTheOwnHour(): void
    {
        // every hourly run over three days, each a few minutes into the hour
        for ($hour = 0; $hour < 72; $hour++) {
            Date::$now = self::FIVE_AM + $hour * self::HOUR + 60 * ($hour % 7);
            $this->scheduler->check();
        }

        $this->assertSame(3, $this->spawnedRefreshes);
        $this->assertSame(0, $this->refreshes);
        $this->assertSame(5, (int) gmdate('G', (int) $this->store->getRefreshedAt()));
    }

    public function testARunEarlierInTheHourThanYesterdaysStillRefreshes(): void
    {
        Date::$now = self::FIVE_AM + 59 * 60;
        $this->scheduler->check();

        Date::$now = self::FIVE_AM + self::DAY;
        $this->scheduler->check();

        $this->assertSame(2, $this->spawnedRefreshes);
    }

    public function testAOnceADayCronOutsideTheOwnHourRefreshesEveryDay(): void
    {
        // 04:00 each day, an hour before the own hour; the first run only stores the empty list
        for ($day = 0; $day <= 4; $day++) {
            Date::$now = self::FIVE_AM - self::HOUR + $day * self::DAY;
            $this->scheduler->check();
            $this->assertSame($day, $this->refreshes);
        }

        $this->assertSame([], $this->scheduler->commands);
    }

    public function testASchedulerThatOnlyRunsInTheOwnHourAndKillsTheSpawnRefreshesInTheRun(): void
    {
        // a once-a-day unit at 05:00 that kills its children on exit
        $this->scheduler->onSpawn = null;

        $this->scheduler->check();
        Date::$now = self::FIVE_AM + self::DAY;
        $this->scheduler->check();
        $this->assertSame(0, $this->refreshes);

        Date::$now = self::FIVE_AM + 2 * self::DAY;
        $this->scheduler->check();
        $this->assertSame(1, $this->refreshes);
        $this->assertCount(2, $this->scheduler->commands);
    }

    public function testAListFirstStoredEarlierInTheDayIsStillRefreshedInTheOwnHour(): void
    {
        Date::$now = self::FIVE_AM - 2 * self::HOUR;
        $this->scheduler->check();

        Date::$now = self::FIVE_AM;
        $this->scheduler->check();

        $this->assertSame(1, $this->spawnedRefreshes);
    }

    public function testASecondRunInTheOwnHourDoesNotRefreshAgain(): void
    {
        $this->scheduler->check();

        Date::$now = self::FIVE_AM + 30 * 60;
        $this->scheduler->check();

        $this->assertCount(1, $this->scheduler->commands);
    }

    public function testAnInstallationThatCannotSpawnRefreshesInTheScheduledRunOfItsHour(): void
    {
        $this->scheduler->spawnable = false;

        Date::$now = self::FIVE_AM - self::HOUR;
        $this->scheduler->check();
        $this->assertSame(0, $this->refreshes);

        Date::$now = self::FIVE_AM;
        $this->scheduler->check();
        $this->assertSame(1, $this->refreshes);
        $this->assertSame([], $this->scheduler->commands);
    }

    public function testAMissedOwnHourIsCaughtUpInTheNextScheduledRun(): void
    {
        $this->scheduler->check();

        // not yet the own hour
        Date::$now = self::FIVE_AM + self::DAY - 1;
        $this->scheduler->check();
        $this->assertSame(0, $this->refreshes);

        // nothing drove the scheduler at 05:00, the next run is at 06:00
        Date::$now = self::FIVE_AM + self::DAY + self::HOUR;
        $this->scheduler->check();
        $this->assertSame(1, $this->refreshes);
        $this->assertCount(1, $this->scheduler->commands);
    }

    public function testAfterACatchUpTheNextOwnHourRefreshesInTheBackgroundAgain(): void
    {
        $this->scheduler->check();

        // nothing drove the scheduler at 05:00 on the second day, so 06:10 catches up
        Date::$now = self::FIVE_AM + self::DAY + self::HOUR + 10 * 60;
        $this->scheduler->check();
        $this->assertSame(1, $this->refreshes);

        // the third day's own hour comes less than 23 hours after the catch-up
        for ($day = 2; $day <= 4; $day++) {
            Date::$now = self::FIVE_AM + $day * self::DAY;
            $this->scheduler->check();
        }

        $this->assertSame(4, $this->spawnedRefreshes);
        $this->assertSame(1, $this->refreshes);
    }

    public function testASpawnedRefreshThatNeverCompletedIsCaughtUpInTheScheduledRun(): void
    {
        // a scheduler unit that kills its children on exit
        $this->scheduler->onSpawn = null;

        $this->scheduler->check();
        $this->assertSame([], $this->store->getCampaigns());
        $this->assertSame(self::FIVE_AM, $this->store->getRefreshedAt());

        // the next day's own hour spawns again, and that one is killed too
        Date::$now = self::FIVE_AM + self::DAY;
        $this->scheduler->check();
        $this->assertCount(2, $this->scheduler->commands);

        Date::$now = self::FIVE_AM + self::DAY + self::HOUR;
        $this->scheduler->check();
        $this->assertSame(1, $this->refreshes);
    }

    public function testAFailedRefreshIsRetriedInTheOwnHourTheNextDay(): void
    {
        // the refresher stores the empty list whether it succeeds or not
        $this->scheduler->check();

        Date::$now = self::FIVE_AM + self::DAY - self::HOUR;
        $this->scheduler->check();
        $this->assertSame(1, $this->spawnedRefreshes);

        Date::$now = self::FIVE_AM + self::DAY;
        $this->scheduler->check();
        $this->assertSame(2, $this->spawnedRefreshes);
    }

    public function testAFinishedEvaluationIsNotRunAgain(): void
    {
        $this->scheduler->onSpawn = function () {
            $this->spawnedRefreshes++;
            $this->store->saveEmpty();
            $this->results->save([], (int) $this->store->getRefreshedAt());
        };

        for ($hour = 0; $hour < 24; $hour++) {
            Date::$now = self::FIVE_AM + $hour * self::HOUR;
            $this->scheduler->check();
        }

        $this->assertSame(1, $this->spawnedRefreshes);
        $this->assertSame(0, $this->evaluations);
    }

    public function testAnEvaluationKilledWithItsSpawnedRefreshRunsAgainOnceAnHourHasPassed(): void
    {
        $this->scheduler->onSpawn = function () {
            $this->spawnedRefreshes++;
            $this->store->saveEmpty();
            $this->results->start((int) $this->store->getRefreshedAt());
        };

        $this->scheduler->check();

        // it may still be running
        Date::$now = self::FIVE_AM + 30 * 60;
        $this->scheduler->check();
        $this->assertSame(0, $this->evaluations);

        Date::$now = self::FIVE_AM + self::HOUR;
        $this->scheduler->check();
        $this->assertSame(1, $this->evaluations);
        $this->assertFalse($this->results->needsEvaluation());

        Date::$now = self::FIVE_AM + 2 * self::HOUR;
        $this->scheduler->check();
        $this->assertSame(1, $this->evaluations);
        $this->assertSame(0, $this->refreshes);
    }

    public function testAnEvaluationThatNeverFinishesIsStartedAtMostMaxAttemptsTimes(): void
    {
        $this->evaluationsFinish = false;
        $this->scheduler->onSpawn = function () {
            $this->spawnedRefreshes++;
            $this->store->saveEmpty();
            $this->results->start((int) $this->store->getRefreshedAt());
        };

        for ($hour = 0; $hour < 24; $hour++) {
            Date::$now = self::FIVE_AM + $hour * self::HOUR;
            $this->scheduler->check();
        }

        // the spawned refresh started the first
        $this->assertSame(MetricResults::MAX_ATTEMPTS - 1, $this->evaluations);
    }

    public function testAListWhoseEvaluationNeverStartedIsEvaluatedInTheNextRun(): void
    {
        // killed between storing the list and evaluating it
        $this->scheduler->check();
        $this->assertSame(0, $this->evaluations);

        Date::$now = self::FIVE_AM + self::HOUR;
        $this->scheduler->check();
        $this->assertSame(1, $this->evaluations);
    }
}
