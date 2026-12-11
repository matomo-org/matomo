<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Tests\Integration;

use Piwik\Archive\ArchiveInvalidator;
use Piwik\ArchiveProcessor\Rules;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\CronArchive;
use Piwik\Date;
use Piwik\Db;
use Piwik\Option;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeLogger;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * The archiver's own database connection can be closed by the server while it waits for the archiving requests.
 *
 * @group Archiver
 * @group CronArchive
 */
class CronArchiveLostConnectionTest extends IntegrationTestCase
{
    private const KILL_CONNECTION_OPTION = 'CronArchiveLostConnectionTest.killConnection';
    private const LOST_CONNECTION_MESSAGE = 'Lost the database connection while waiting for archiving requests';

    private static bool $loseConnectionInWeekRequest = false;

    public function setUp(): void
    {
        parent::setUp();

        Fixture::createWebsite('2014-12-12 00:01:02');
        Rules::setBrowserTriggerArchiving(false);

        $tracker = Fixture::getTracker(1, '2019-12-10 03:04:05');
        $tracker->setUrl('http://someurl.com/');
        Fixture::checkResponse($tracker->doTrackPageView('page'));

        /** @var ArchiveInvalidator $invalidator */
        $invalidator = StaticContainer::get(ArchiveInvalidator::class);
        $invalidator->markArchivesAsInvalidated([1], ['2019-12-10'], 'day');
    }

    public function tearDown(): void
    {
        if (self::$loseConnectionInWeekRequest) {
            // do not leave the closed connection to the following tests when the archiver did not replace it
            self::$loseConnectionInWeekRequest = false;
            Db::destroyDatabaseObject();
        }

        parent::tearDown();
    }

    public function testInvalidationsAreProcessedWhenTheConnectionIsLostDuringABatch(): void
    {
        // the archiver resets its connection after the first batch anyway, so the day request would not show the problem
        self::$loseConnectionInWeekRequest = true;

        $output = $this->runArchiver();

        Option::clearCachedOption(self::KILL_CONNECTION_OPTION);
        $this->assertFalse(Option::get(self::KILL_CONNECTION_OPTION), 'no archiving request closed the connection');
        $this->assertSame(1, substr_count($output, self::LOST_CONNECTION_MESSAGE));
        $this->assertStringContainsString('Processed 4 archives.', $output);
        $this->assertSame([], $this->getRemainingInvalidations());
    }

    public function testConnectionIsKeptWhenItIsNotLost(): void
    {
        $output = $this->runArchiver();

        $this->assertStringNotContainsString(self::LOST_CONNECTION_MESSAGE, $output);
        $this->assertStringContainsString('Processed 4 archives.', $output);
        $this->assertSame([], $this->getRemainingInvalidations());
    }

    private function runArchiver(): string
    {
        $logger = new FakeLogger();
        $archiver = new CronArchive($logger);
        $archiver->skipInvalidatingRecentDates = true;
        $archiver->init();
        $archiver->run();

        return $logger->output;
    }

    private function getRemainingInvalidations(): array
    {
        return Db::fetchAll('SELECT period, date1, status FROM ' . Common::prefixTable('archive_invalidations'));
    }

    public function provideContainerConfig()
    {
        Date::$now = (int) strtotime('2020-02-03 04:05:06');

        return [
            'observers.global' => \Piwik\DI::add([
                // runs in the archiver: remembers the id of the connection it will use after the week request
                ['CronArchive.alterArchivingRequestUrl', \Piwik\DI::value(function ($url) {
                    if (self::$loseConnectionInWeekRequest && strpos($url, 'period=week') !== false) {
                        Option::set(self::KILL_CONNECTION_OPTION, (string) Db::fetchOne('SELECT CONNECTION_ID()'));
                    }
                })],
                // runs in the archiving request: closes that connection, as a server restart or failover would
                ['CoreAdminHome.archiveReports.start', \Piwik\DI::value(function () {
                    $connectionId = Option::get(self::KILL_CONNECTION_OPTION);
                    if ($connectionId) {
                        Option::delete(self::KILL_CONNECTION_OPTION);
                        Db::query('KILL ' . (int) $connectionId);
                    }
                })],
            ]),
        ];
    }

    /**
     * @return void
     */
    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);
        $fixture->createSuperUser = true;
    }
}
