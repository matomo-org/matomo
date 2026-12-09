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
use Piwik\Plugins\Feedback\Survey\CampaignRefresher;
use Piwik\Plugins\Feedback\tests\Framework\Mock\Survey\InMemoryCampaignStore;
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

    private int $refreshes = 0;

    public function setUp(): void
    {
        parent::setUp();

        Date::$now = self::FIVE_AM;
        $this->store = new InMemoryCampaignStore();
        $this->refresher = $this->createMock(CampaignRefresher::class);
        $this->refresher->method('refresh')->willReturnCallback(function () {
            $this->refreshes++;
            $this->store->saveEmpty();

            return true;
        });
        $this->scheduler = new TestRefreshScheduler($this->store, $this->refresher);
        $this->scheduler->refreshHour = 5;
    }

    public function tearDown(): void
    {
        Date::$now = null;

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

    public function testAnInvalidStoredHourIsChosenAgain(): void
    {
        $this->scheduler->refreshHour = 24;
        $this->scheduler->randomHour = 8;

        $this->assertSame(8, $this->scheduler->getRefreshHour());
    }

    public function testAMissingListIsRefreshedOnlyInTheOwnHour(): void
    {
        Date::$now = self::FIVE_AM - self::HOUR;
        $this->scheduler->check();
        $this->assertSame(0, $this->refreshes);

        Date::$now = self::FIVE_AM + self::HOUR - 1;
        $this->scheduler->check();
        $this->assertSame(1, $this->refreshes);
    }

    public function testTheListIsRefreshedOnceADayInTheOwnHour(): void
    {
        // every hourly run over three days, each a few minutes into the hour
        for ($hour = 0; $hour < 72; $hour++) {
            Date::$now = self::FIVE_AM + $hour * self::HOUR + 60 * ($hour % 7);
            $this->scheduler->check();
        }

        $this->assertSame(3, $this->refreshes);
        $this->assertSame(5, (int) gmdate('G', (int) $this->store->getRefreshedAt()));
    }

    public function testARunEarlierInTheHourThanYesterdaysStillRefreshes(): void
    {
        Date::$now = self::FIVE_AM + 59 * 60;
        $this->scheduler->check();

        Date::$now = self::FIVE_AM + self::DAY;
        $this->scheduler->check();

        $this->assertSame(2, $this->refreshes);
    }

    public function testAMissedOwnHourIsCaughtUpInTheNextRunAfter25Hours(): void
    {
        $this->scheduler->check();

        // due, but not yet the own hour
        Date::$now = self::FIVE_AM + self::DAY - 1;
        $this->scheduler->check();
        $this->assertSame(1, $this->refreshes);

        // nothing drove the scheduler at 05:00, the next run is at 06:00
        Date::$now = self::FIVE_AM + self::DAY + self::HOUR;
        $this->scheduler->check();
        $this->assertSame(2, $this->refreshes);
    }

    public function testAFailedRefreshIsRetriedInTheOwnHourTheNextDay(): void
    {
        // the refresher stores the empty list whether it succeeds or not
        $this->scheduler->check();

        Date::$now = self::FIVE_AM + self::DAY - self::HOUR;
        $this->scheduler->check();
        $this->assertSame(1, $this->refreshes);

        Date::$now = self::FIVE_AM + self::DAY;
        $this->scheduler->check();
        $this->assertSame(2, $this->refreshes);
    }
}
