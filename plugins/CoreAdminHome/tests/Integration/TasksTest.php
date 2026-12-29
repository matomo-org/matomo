<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CoreAdminHome\tests\Integration;

use Piwik\Archive\ArchivePurger;
use Piwik\ArchiveProcessor\Rules;
use Piwik\Common;
use Piwik\DataAccess\ArchiveTableCreator;
use Piwik\DataAccess\ArchiveWriter;
use Piwik\Config;
use Piwik\Date;
use Piwik\Db;
use Piwik\Mail;
use Piwik\Option;
use Piwik\Plugins\CoreAdminHome\Emails\JsTrackingCodeMissingEmail;
use Piwik\Plugins\CoreAdminHome\Emails\TrackingFailuresEmail;
use Piwik\Plugins\CoreAdminHome\Tasks;
use Piwik\Plugins\CoreAdminHome\TrackingFailuresNotificationSettings;
use Piwik\Plugins\CoreAdminHome\Tasks\ArchivesToPurgeDistributedList;
use Piwik\Plugins\SegmentEditor\Model as SegmentModel;
use Piwik\Scheduler\Task;
use Piwik\Tests\Fixtures\RawArchiveDataWithTempAndInvalidated;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Failures;
use Piwik\Tracker\Request;
use Piwik\Log\NullLogger;

/**
 * @group Core
 */
class TasksTest extends IntegrationTestCase
{
    /**
     * @var RawArchiveDataWithTempAndInvalidated
     */
    public static $fixture;

    /**
     * @var Tasks
     */
    private $tasks;

    /**
     * @var Date
     */
    private $january;

    /**
     * @var Date
     */
    private $february;

    /**
     * @var Mail
     */
    private $mail;

    public function setUp(): void
    {
        parent::setUp();

        self::$fixture->loginAsSuperUser();

        $this->january = Date::factory('2015-01-01');
        $this->february = Date::factory('2015-02-01');

        $archivePurger = new ArchivePurger();
        $archivePurger->setYesterdayDate(Date::factory('2015-02-26'));
        $archivePurger->setNow(Date::factory('2015-02-27 08:00:00')->getTimestamp());

        $this->tasks = new Tasks($archivePurger, new NullLogger(), new Failures(), new TrackingFailuresNotificationSettings());

        $this->mail = null;
    }

    public function tearDown(): void
    {
        Rules::$disablePureOutdatedArchive = false;

        parent::tearDown();
    }

    public function testPurgeInvalidatedArchivesPurgesCorrectInvalidatedArchivesAndOnlyPurgesDataForDatesAndSitesInInvalidatedReportsDistributedList()
    {
        $this->setUpInvalidatedReportsDistributedList($dates = array($this->february));

        $this->tasks->purgeInvalidatedArchives();

        self::$fixture->assertInvalidatedArchivesPurged($this->february);
        self::$fixture->assertInvalidatedArchivesNotPurged($this->january);

        // assert invalidated reports distributed list has changed
        $archivesToPurgeDistributedList = new ArchivesToPurgeDistributedList();
        $yearMonths = $archivesToPurgeDistributedList->getAll();

        $this->assertEmpty($yearMonths);
    }

    public function testPurgeInvalidatedArchivesKeepsBrowserArchiveMarkerWhenPurgeFails(): void
    {
        $key = ArchiveWriter::BROWSER_ARCHIVE_PURGE_PREFIX . '2015-01';
        Option::set($key, '2015-01');

        $archivePurger = $this->createMock(ArchivePurger::class);
        $archivePurger->expects($this->once())->method('purgeInvalidatedArchivesFrom')->willReturnCallback(function (Date $date) use ($key): void {
            $this->assertSame('2015-01', $date->toString('Y-m'));
            $this->assertFalse(Option::get($key));
            throw new \RuntimeException('purge failed');
        });
        $tasks = new Tasks($archivePurger, new NullLogger(), new Failures(), new TrackingFailuresNotificationSettings());

        try {
            $tasks->purgeInvalidatedArchives();
            $this->fail('Expected the purge failure to be rethrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('purge failed', $e->getMessage());
        }

        Option::clearCachedOption($key);
        $this->assertSame('2015-01', Option::get($key));
    }

    public function testPurgeOutdatedArchivesSkipsPurgingWhenBrowserArchivingDisabledAndCronArchiveTriggerNotPresent()
    {
        Rules::setBrowserTriggerArchiving(false);
        $wasPurged = $this->tasks->purgeOutdatedArchives();
        $this->assertFalse($wasPurged);
    }

    public function testPurgeOutdatedArchivesPurgesWhenBrowserArchivingEnabledAndCronArchiveTriggerPresent()
    {
        Rules::setBrowserTriggerArchiving(false);
        Rules::$disablePureOutdatedArchive = true;

        $wasPurged = $this->tasks->purgeOutdatedArchives();
        $this->assertTrue($wasPurged);
    }

    public function testPurgeOrphanedArchivesPreservesArchivesOfAStillUsedSegmentWithTheSameHash()
    {
        $idSite = Fixture::createWebsite('2015-01-01 00:00:00');

        $segmentModel = new SegmentModel();

        // A segment that is still in use, with a space in its definition written as %20
        $idSegmentInUse = $segmentModel->createSegment([
            'name' => 'Still in use',
            'definition' => 'pageUrl=@a%20b',
            'login' => 'user1',
            'enable_only_idsite' => $idSite,
        ]);

        // A second segment with the same definition in a different encoding, which gets deleted
        $idSegmentDeleted = $segmentModel->createSegment([
            'name' => 'Deleted',
            'definition' => 'pageUrl=@a+b',
            'login' => 'user2',
            'enable_only_idsite' => $idSite,
        ]);
        $segmentModel->deleteSegment($idSegmentDeleted);

        // Both definitions have the same hash, which means both segments share the same archives
        $hash = $segmentModel->getSegment($idSegmentInUse)['hash'];
        $this->assertSame($hash, $segmentModel->getSegment($idSegmentDeleted)['hash']);

        $numericTable = ArchiveTableCreator::getNumericTable($this->january, true);
        Db::exec(sprintf(
            "INSERT INTO `%s` (idarchive, idsite, name, value, date1, date2, period, ts_archived)"
            . " VALUES (9001, %d, 'done%s.VisitsSummary', %d, '2015-01-03', '2015-01-03', 1, '2015-01-03 12:12:12')",
            $numericTable,
            $idSite,
            $hash,
            ArchiveWriter::DONE_OK
        ));

        $this->tasks->purgeOrphanedArchives();

        $this->assertEquals(
            1,
            Db::fetchOne("SELECT COUNT(*) FROM `$numericTable` WHERE idarchive = 9001"),
            'the archives of the segment that is still in use must not be purged'
        );
    }

    public function testScheduleAddsRightAmountOfTasks()
    {
        Fixture::createWebsite('2012-01-01 00:00:00');
        Fixture::createWebsite(Date::now()->subDay(5)->getDatetime());
        Fixture::createWebsite(Date::now()->subDay(2)->getDatetime());
        Fixture::createWebsite(Date::now()->subDay(4)->getDatetime());
        Fixture::createWebsite(Date::now()->getDatetime());

        $this->tasks->schedule();

        $tasks = $this->tasks->getScheduledTasks();
        $tasks = array_map(function (Task $task) {
            return $task->getMethodName() . '.' . $task->getMethodParameter();
        }, $tasks);

        $expected = [
            'invalidateOutdatedArchives.',
            'deleteOldFingerprintSalts.',
            'purgeOutdatedArchives.',
            'purgeInvalidatedArchives.',
            'purgeBrokenArchivesCurrentMonth.',
            'purgeInvalidationsForDeletedSites.',
            'purgeOrphanedArchives.',
            'optimizeArchiveTable.',
            'cleanupTrackingFailures.',
            'notifyTrackingFailures.',
            'updateSpammerList.',
            'checkSiteHasTrackedVisits.2',
            'checkSiteHasTrackedVisits.3',
            'checkSiteHasTrackedVisits.4',
            'checkSiteHasTrackedVisits.5',
        ];
        $this->assertEquals($expected, $tasks);
    }

    public function testScheduleAddsTrackingCodeRemindersForOtherSitesWhenACreationDateCannotBeParsed()
    {
        Fixture::createWebsite(Date::now()->subDay(5)->getDatetime());
        $idSite = Fixture::createWebsite(Date::now()->subDay(2)->getDatetime());
        Fixture::createWebsite(Date::now()->subDay(4)->getDatetime());
        Db::query('UPDATE ' . Common::prefixTable('site') . ' SET ts_created = ? WHERE idsite = ?', ['1990-01-01 00:00:00', $idSite]);

        $this->tasks->schedule();

        $reminders = [];
        foreach ($this->tasks->getScheduledTasks() as $task) {
            if ($task->getMethodName() === 'checkSiteHasTrackedVisits') {
                $reminders[] = $task->getMethodParameter();
            }
        }
        $this->assertEquals([1, 3], $reminders);
    }

    public function testCheckSiteHasTrackedVisitsDoesNothingIfTheSiteHasVisits()
    {
        $idSite = Fixture::createWebsite('2012-01-01 00:00:00');

        $tracker = Fixture::getTracker($idSite, '2014-02-02 03:04:05');
        Fixture::checkResponse($tracker->doTrackPageView('alskdjfs'));

        $this->assertEquals(1, Db::fetchOne("SELECT COUNT(*) FROM " . Common::prefixTable('log_visit')));

        $this->tasks->checkSiteHasTrackedVisits($idSite);

        $this->assertEmpty($this->mail);
    }

    public function testCheckSiteHasTrackedVisitsDoesNothingIfSiteHasNoCreationUser()
    {
        $idSite = Fixture::createWebsite('2012-01-01 00:00:00');
        Db::query("UPDATE " . Common::prefixTable('site') . ' SET creator_login = NULL WHERE idsite = ' . $idSite . ';');

        $this->assertEquals(0, Db::fetchOne("SELECT COUNT(*) FROM " . Common::prefixTable('log_visit')));

        $this->tasks->checkSiteHasTrackedVisits($idSite);

        $this->assertEmpty($this->mail);
    }

    public function testCheckSitesHasTrackedVisitsSendsJsCodeMissingEmailIfSiteHasNoVisitsAndCreationUser()
    {
        $idSite = Fixture::createWebsite('2012-01-01 00:00:00');

        $this->assertEquals(0, Db::fetchOne("SELECT COUNT(*) FROM " . Common::prefixTable('log_visit')));

        $this->tasks->checkSiteHasTrackedVisits($idSite);

        $this->assertInstanceOf(JsTrackingCodeMissingEmail::class, $this->mail);

        /** @var JsTrackingCodeMissingEmail $mail */
        $mail = $this->mail;
        $this->assertEquals($mail->getLogin(), 'superUserLogin');
        $this->assertEquals($mail->getEmailAddress(), 'hello@example.org');
        $this->assertEquals($mail->getIdSite(), $idSite);
    }

    public function testCleanupTrackingFailuresDoesNotCauseAnyException()
    {
        self::expectNotToPerformAssertions();

        // it is only calling one method which is already tested... no need to write complex tests for it
        $this->tasks->cleanupTrackingFailures();
    }

    public function testNotifyTrackingFailuresDoesNotSendAnyMailWhenThereAreNoTrackingRequests()
    {
        $this->tasks->notifyTrackingFailures();
        $this->assertNull($this->mail);
    }

    public function testNotifyTrackingFailuresSendsMailWhenThereAreTrackingFailures()
    {
        $failures = new Failures();
        $failures->logFailure(1, new Request(array('idsite' => 9999, 'rec' => 1)));
        $failures->logFailure(1, new Request(array('idsite' => 9998, 'rec' => 1)));
        Fixture::createSuperUser(false);
        $this->tasks->notifyTrackingFailures();

        /** @var TrackingFailuresEmail $mail */
        $mail = $this->mail;
        $this->assertInstanceOf(TrackingFailuresEmail::class, $mail);
        $this->assertEquals('superUserLogin', $mail->getLogin());
        $this->assertEquals('hello@example.org', $mail->getEmailAddress());
        $this->assertEquals(2, $mail->getNumFailures());
    }

    public function testNotifyTrackingFailuresDoesNotSendAnyMailWhenDisabledInConfig()
    {
        Config::setSetting('General', 'enable_tracking_failures_notification', 0);
        (new Failures())->logFailure(1, new Request(['idsite' => 9999, 'rec' => 1]));
        Fixture::createSuperUser(false);

        $this->tasks->notifyTrackingFailures();

        $this->assertNull($this->mail);
        $this->assertCount(1, (new Failures())->getAllFailures());
    }

    public function testNotifyTrackingFailuresDoesNotCountFailuresOfExcludedSites()
    {
        $idSiteExcluded = Fixture::createWebsite('2014-01-02 03:04:05');
        $idSiteNotExcluded = Fixture::createWebsite('2014-01-02 03:04:05');
        (new TrackingFailuresNotificationSettings())->save(true, [$idSiteExcluded]);

        $failures = new Failures();
        $failures->logFailure(2, new Request(['idsite' => $idSiteExcluded, 'rec' => 1]));
        $failures->logFailure(2, new Request(['idsite' => $idSiteNotExcluded, 'rec' => 1]));
        $failures->logFailure(1, new Request(['idsite' => 9999, 'rec' => 1]));
        Fixture::createSuperUser(false);

        $this->tasks->notifyTrackingFailures();

        $this->assertInstanceOf(TrackingFailuresEmail::class, $this->mail);
        $this->assertSame(2, $this->mail->getNumFailures());
    }

    public function testNotifyTrackingFailuresDoesNotSendAnyMailWhenAllFailuresBelongToExcludedSites()
    {
        $idSite = Fixture::createWebsite('2014-01-02 03:04:05');
        (new TrackingFailuresNotificationSettings())->save(true, [$idSite]);
        (new Failures())->logFailure(2, new Request(['idsite' => $idSite, 'rec' => 1]));
        Fixture::createSuperUser(false);

        $this->tasks->notifyTrackingFailures();

        $this->assertNull($this->mail);
    }

    /**
     * @param Date[] $dates
     */
    private function setUpInvalidatedReportsDistributedList($dates)
    {
        $yearMonths = array();
        foreach ($dates as $date) {
            $yearMonths[] = $date->toString('Y_m');
        }

        $archivesToPurgeDistributedList = new ArchivesToPurgeDistributedList();
        $archivesToPurgeDistributedList->add($yearMonths);
    }

    public function provideContainerConfig()
    {
        return [
            'observers.global' => \Piwik\DI::add([
                ['Mail.send', \Piwik\DI::value(function (Mail $mail): void {
                    $this->mail = $mail;
                })],
            ]),
        ];
    }

    /**
     * @param Fixture $fixture
     */
    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);
        $fixture->createSuperUser = true;
    }
}

TasksTest::$fixture = new RawArchiveDataWithTempAndInvalidated();
