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
use Piwik\Config;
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

    private const UNREACHABLE_PORT = 3399;
    public const RETRY_MESSAGE = 'Could not read from the database after the archiving requests';

    private static bool $loseConnectionInWeekRequest = false;

    private static bool $makeDatabaseUnreachableInWeekRequest = false;

    private static ?array $databaseConfig = null;

    private static ?string $connectionIdInWeekRequest = null;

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

        self::$makeDatabaseUnreachableInWeekRequest = false;
        self::$connectionIdInWeekRequest = null;
        self::makeDatabaseReachable();

        parent::tearDown();
    }

    public function testInvalidationsAreProcessedWhenTheConnectionIsLostDuringABatch(): void
    {
        // the archiver resets its connection after the first batch anyway, so the day request would not show the problem
        self::$loseConnectionInWeekRequest = true;

        $output = $this->runArchiver();

        Option::clearCachedOption(self::KILL_CONNECTION_OPTION);
        $this->assertFalse(Option::get(self::KILL_CONNECTION_OPTION), 'no archiving request closed the connection');
        $this->assertSame(1, substr_count($output, self::RETRY_MESSAGE));
        $this->assertStringContainsString('Processed 4 archives.', $output);
        $this->assertSame([], $this->getRemainingInvalidations());
    }

    public function testConnectionIsKeptWhenItIsNotLost(): void
    {
        $output = $this->runArchiver();

        $this->assertNotNull(self::$connectionIdInWeekRequest);
        $this->assertSame(self::$connectionIdInWeekRequest, (string) Db::fetchOne('SELECT CONNECTION_ID()'));
        $this->assertStringNotContainsString(self::RETRY_MESSAGE, $output);
        $this->assertStringContainsString('Processed 4 archives.', $output);
        $this->assertSame([], $this->getRemainingInvalidations());
    }

    public function testArchiverWaitsForTheDatabaseWhenItIsUnreachableAfterABatch(): void
    {
        self::$loseConnectionInWeekRequest = true;
        self::$makeDatabaseUnreachableInWeekRequest = true;

        // the database is back when the archiver tries a third new connection
        $logger = new class extends FakeLogger {
            public int $failedAttempts = 0;

            public function log($level, $message, array $context = []): void
            {
                parent::log($level, $message, $context);

                if (str_contains((string) $message, CronArchiveLostConnectionTest::RETRY_MESSAGE) && ++$this->failedAttempts === 3) {
                    CronArchiveLostConnectionTest::makeDatabaseReachable();
                }
            }
        };

        $output = $this->runArchiver($logger, 1);

        $this->assertSame(3, substr_count($output, self::RETRY_MESSAGE));
        // a new connection is tried right away after the lost one, the archiver only waits before the following ones
        $this->assertSame(1, substr_count($output, 'reconnecting in 0s.'));
        $this->assertSame(2, substr_count($output, 'Connection refused), reconnecting in 1s.'));
        $this->assertStringContainsString('Processed 4 archives.', $output);
        $this->assertSame([], $this->getRemainingInvalidations());
    }

    public function testArchiverKeepsWaitingForTheDatabaseWhenTheLogCannotBeWritten(): void
    {
        self::$loseConnectionInWeekRequest = true;
        self::$makeDatabaseUnreachableInWeekRequest = true;

        // like a log that is written to the unreachable database
        $logger = new class extends FakeLogger {
            public int $failedAttempts = 0;

            public function log($level, $message, array $context = []): void
            {
                parent::log($level, $message, $context);

                if (!str_contains((string) $message, CronArchiveLostConnectionTest::RETRY_MESSAGE)) {
                    return;
                }

                if (++$this->failedAttempts === 3) {
                    CronArchiveLostConnectionTest::makeDatabaseReachable();
                }

                throw new \Zend_Db_Adapter_Exception('Connection refused');
            }
        };

        $output = $this->runArchiver($logger);

        $this->assertSame(3, substr_count($output, self::RETRY_MESSAGE));
        $this->assertStringContainsString('Processed 4 archives.', $output);
        $this->assertSame([], $this->getRemainingInvalidations());
    }

    public function testArchiverGivesUpWhenTheDatabaseStaysUnreachableAfterABatch(): void
    {
        self::$loseConnectionInWeekRequest = true;
        self::$makeDatabaseUnreachableInWeekRequest = true;
        $logger = new FakeLogger();

        try {
            $this->runArchiver($logger);
            $this->fail('the archiver did not stop');
        } catch (\Zend_Db_Adapter_Exception $e) {
            $this->assertStringContainsString('Connection refused', $e->getMessage());
        }

        self::makeDatabaseReachable();

        // the lost connection, then 12 new ones
        $this->assertSame(12, substr_count($logger->output, self::RETRY_MESSAGE));
        $this->assertStringContainsString('Processed 0 archives.', $this->runArchiver(), 'the week is still in progress');
    }

    public static function makeDatabaseReachable(): void
    {
        if (null === self::$databaseConfig) {
            return;
        }

        Config::getInstance()->database = self::$databaseConfig;
        self::$databaseConfig = null;
        Db::destroyDatabaseObject();
    }

    private static function makeDatabaseUnreachable(): void
    {
        self::$databaseConfig = Config::getInstance()->database;

        // a TCP port nothing listens on, also when the tests connect through a socket
        $database = self::$databaseConfig;
        $database['host'] = '127.0.0.1';
        $database['port'] = self::UNREACHABLE_PORT;
        $database['unix_socket'] = '';
        Config::getInstance()->database = $database;
    }

    private function runArchiver(?FakeLogger $logger = null, int $dbReconnectWaitSeconds = 0): string
    {
        $logger = $logger ?? new FakeLogger();
        $archiver = new CronArchive($logger);
        $archiver->skipInvalidatingRecentDates = true;
        $archiver->dbReconnectWaitSeconds = $dbReconnectWaitSeconds;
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
                    if (strpos($url, 'period=week') !== false) {
                        self::$connectionIdInWeekRequest = (string) Db::fetchOne('SELECT CONNECTION_ID()');
                    }

                    if (self::$loseConnectionInWeekRequest && strpos($url, 'period=week') !== false) {
                        Option::set(self::KILL_CONNECTION_OPTION, (string) Db::fetchOne('SELECT CONNECTION_ID()'));
                    }

                    // from now on the archiver can't open a connection, its archiving requests still can
                    if (self::$makeDatabaseUnreachableInWeekRequest && null === self::$databaseConfig && strpos($url, 'period=week') !== false) {
                        self::makeDatabaseUnreachable();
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
