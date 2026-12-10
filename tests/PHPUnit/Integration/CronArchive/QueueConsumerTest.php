<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\CronArchive;

use Piwik\Archive\ArchiveInvalidator;
use Piwik\ArchiveProcessor\Rules;
use Piwik\Common;
use Piwik\Config;
use Piwik\Period\Day;
use Piwik\Period\Factory;
use Piwik\Period\Month;
use Piwik\Period\Week;
use Piwik\Period\Year;
use Piwik\Period\Range;
use Piwik\Plugins\CustomDimensions;
use Piwik\Container\StaticContainer;
use Piwik\CronArchive;
use Piwik\CronArchive\FixedSiteIds;
use Piwik\CronArchive\QueueConsumer;
use Piwik\CronArchive\SegmentArchiving;
use Piwik\DataAccess\ArchiveFailures;
use Piwik\DataAccess\ArchiveTableCreator;
use Piwik\DataAccess\ArchiveWriter;
use Piwik\DataAccess\Model;
use Piwik\Date;
use Piwik\Db;
use Piwik\Piwik;
use Piwik\Plugins\SegmentEditor\API;
use Piwik\Segment;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Log\LoggerInterface;
use Piwik\Log\NullLogger;

class QueueConsumerTest extends IntegrationTestCase
{
    public function testConsumerIgnoresPeriodsThatHaveBeenDisabledInApi()
    {
        Fixture::createWebsite('2015-02-03');
        Fixture::createWebsite('2015-02-03');
        Fixture::createWebsite('2015-02-03');
        Fixture::createWebsite('2015-02-03');

        // force archiving so we don't skip those without visits
        Piwik::addAction('Archiving.getIdSitesToArchiveWhenNoVisits', function (&$idSites) {
            $idSites[] = 1;
            $idSites[] = 2;
            $idSites[] = 3;
            $idSites[] = 4;
        });

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();

        $archiveFilter = $this->makeTestArchiveFilter();

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1, 2, 3, 4]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            $cronArchive,
            $archiveFilter
        );

        $invalidations = [
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 2, 'name' => 'done', 'idsite' => 2, 'date1' => '2018-03-04', 'date2' => '2018-03-11', 'period' => Week::PERIOD_ID, 'report' => null],
            ['idarchive' => 3, 'name' => 'done', 'idsite' => 3, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => null],
            ['idarchive' => 4, 'name' => 'done', 'idsite' => 4, 'date1' => '2018-01-01', 'date2' => '2018-12-31', 'period' => Year::PERIOD_ID, 'report' => null],
        ];

        $this->insertInvalidations($invalidations);

        Config::getInstance()->General['enabled_periods_API'] = 'day,week,range';

        $iteratedInvalidations = [];
        while (true) {
            $next = $queueConsumer->getNextArchivesToProcess();
            if ($next === null) {
                break;
            }

            foreach ($next as &$item) {
                $this->simulateJobStart($item['idinvalidation']);

                unset($item['periodObj']);
                unset($item['idinvalidation']);
                unset($item['ts_invalidated']);
            }

            $iteratedInvalidations[] = $next;
        }

        $expectedInvalidationsFound = [
            [
                [
                    'idarchive' => '1',
                    'name' => 'done',
                    'idsite' => '1',
                    'date1' => '2018-03-04',
                    'date2' => '2018-03-04',
                    'period' => '1',
                    'ts_started' => null,
                    'status' => '0',
                    'report' => null,
                    'plugin' => null,
                    'segment' => '',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
            [],
            [
                [
                    'idarchive' => '2',
                    'name' => 'done',
                    'idsite' => '2',
                    'date1' => '2018-03-04',
                    'date2' => '2018-03-11',
                    'period' => '2',
                    'ts_started' => null,
                    'status' => '0',
                    'report' => null,
                    'plugin' => null,
                    'segment' => '',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
            [],
            [],
            [],
        ];

        $this->assertEquals($expectedInvalidationsFound, $iteratedInvalidations, "Invalidations inserted:\n" . var_export($invalidations, true));
    }

    public function testInvalidateConsumeOrder()
    {
        Fixture::createWebsite('2015-02-03');
        Fixture::createWebsite('2020-04-06');
        Fixture::createWebsite('2010-04-06');

        CustomDimensions\API::getInstance()->configureNewCustomDimension(1, 'custom 1', 'visit', true);

        Rules::setBrowserTriggerArchiving(false);
        API::getInstance()->add('testegment', 'browserCode==IE;dimension1==val', 1, true);
        API::getInstance()->add('testegment2', 'browserCode==ff', false);
        Rules::setBrowserTriggerArchiving(true);

        // force archiving so we don't skip those without visits
        Piwik::addAction('Archiving.getIdSitesToArchiveWhenNoVisits', function (&$idSites) {
            $idSites[] = 1;
            $idSites[] = 2;
        });

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();

        $archiveFilter = $this->makeTestArchiveFilter();

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1, 2, 3]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            $cronArchive,
            $archiveFilter
        );

        $segmentHash = (new Segment('browserCode==IE;dimension1==val', [1]))->getHash();
        $segmentHash2 = (new Segment('browserCode==ff', [1]))->getHash();

        $invalidations = [
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-07', 'date2' => '2018-03-07', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-08', 'date2' => '2018-03-08', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => null], // intersecting period
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-11', 'period' => Week::PERIOD_ID, 'report' => null], // intersecting period

            ['idarchive' => 1, 'name' => 'done.Actions', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID, 'report' => 'testReport'], // intersecting period
            ['idarchive' => 1, 'name' => 'done.Actions', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => 'testReport'], // intersecting period
            ['idarchive' => 1, 'name' => 'done.Actions', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-11', 'period' => Week::PERIOD_ID, 'report' => 'testReport'], // intersecting period

            // some or all subperiods before site was created
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 2, 'date1' => '2020-04-04', 'date2' => '2020-04-04', 'period' => Day::PERIOD_ID, 'report' => 'testReport'],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 2, 'date1' => '2020-03-30', 'date2' => '2020-04-05', 'period' => Week::PERIOD_ID, 'report' => 'testReport'], // intersecting period

            // segment days run next to "all visits", segment week/month wait for the segment days
            ['idarchive' => 1, 'name' => 'done' . $segmentHash, 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done' . $segmentHash, 'idsite' => 1, 'date1' => '2018-03-07', 'date2' => '2018-03-07', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done' . $segmentHash, 'idsite' => 1, 'date1' => '2018-03-08', 'date2' => '2018-03-08', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done' . $segmentHash, 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done' . $segmentHash, 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done' . $segmentHash, 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-11', 'period' => Week::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done' . $segmentHash, 'idsite' => 2, 'date1' => '2018-03-04', 'date2' => '2018-03-11', 'period' => Week::PERIOD_ID, 'report' => null],

            // removed as segment not configured to auto archive
            ['idarchive' => 1, 'name' => 'done' . $segmentHash2, 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-11', 'period' => Week::PERIOD_ID, 'report' => null],

            // removed as invalid plugin
            ['idarchive' => 1, 'name' => 'done.MyPlugin', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-11', 'period' => Week::PERIOD_ID, 'report' => 'testReport'],

            // removed as duplicates
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID, 'report' => null],
            // dupliactes not removed as skipped due to intersecting period
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => null],

            // high ts_invalidated, should not be selected
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-01-01', 'date2' => '2018-01-31', 'period' => Month::PERIOD_ID, 'report' => null, 'ts_invalidated' => Date::factory(time() + 300)->getDatetime()],
        ];

        shuffle($invalidations);

        $this->insertInvalidations($invalidations);

        $iteratedInvalidations = [];
        while (true) {
            $next = $queueConsumer->getNextArchivesToProcess();
            if ($next === null) {
                break;
            }

            foreach ($next as &$item) {
                $this->simulateJobStart($item['idinvalidation']);

                unset($item['periodObj']);
                unset($item['idinvalidation']);
                unset($item['ts_invalidated']);
            }

            $iteratedInvalidations[] = $next;
        }

        $expectedInvalidationsFound = [
            [
                [
                    'idarchive' => '1',
                    'idsite' => '1',
                    'date1' => '2018-03-08',
                    'date2' => '2018-03-08',
                    'period' => '1',
                    'name' => 'done',
                    'report' => null,
                    'plugin' => null,
                    'segment' => '',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
                [
                    'idarchive' => '1',
                    'idsite' => '1',
                    'date1' => '2018-03-07',
                    'date2' => '2018-03-07',
                    'period' => '1',
                    'name' => 'done',
                    'report' => null,
                    'plugin' => null,
                    'segment' => '',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
                [
                    'idarchive' => '1',
                    'idsite' => '1',
                    'date1' => '2018-03-06',
                    'date2' => '2018-03-06',
                    'period' => '1',
                    'name' => 'done',
                    'report' => null,
                    'plugin' => null,
                    'segment' => '',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
            [
                [
                    'idarchive' => '1',
                    'idsite' => '1',
                    'date1' => '2018-03-08',
                    'date2' => '2018-03-08',
                    'period' => '1',
                    'name' => 'done' . $segmentHash,
                    'report' => null,
                    'plugin' => null,
                    'segment' => 'browserCode==IE;dimension1==val',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
                [
                    'idarchive' => '1',
                    'idsite' => '1',
                    'date1' => '2018-03-07',
                    'date2' => '2018-03-07',
                    'period' => '1',
                    'name' => 'done' . $segmentHash,
                    'report' => null,
                    'plugin' => null,
                    'segment' => 'browserCode==IE;dimension1==val',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
                [
                    'idarchive' => '1',
                    'idsite' => '1',
                    'date1' => '2018-03-06',
                    'date2' => '2018-03-06',
                    'period' => '1',
                    'name' => 'done' . $segmentHash,
                    'report' => null,
                    'plugin' => null,
                    'segment' => 'browserCode==IE;dimension1==val',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
            [
                [
                    'idarchive' => '1',
                    'idsite' => '1',
                    'date1' => '2018-03-04',
                    'date2' => '2018-03-04',
                    'period' => '1',
                    'name' => 'done',
                    'report' => null,
                    'plugin' => null,
                    'segment' => '',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
            [
                [
                    'idarchive' => '1',
                    'idsite' => '1',
                    'date1' => '2018-03-04',
                    'date2' => '2018-03-04',
                    'period' => '1',
                    'name' => 'done' . $segmentHash,
                    'report' => null,
                    'plugin' => null,
                    'segment' => 'browserCode==IE;dimension1==val',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
            [],
            [], // end of idsite=1
            [
                [
                    'idarchive' => '1',
                    'idsite' => '2',
                    'date1' => '2020-03-30',
                    'date2' => '2020-04-05',
                    'period' => '2',
                    'name' => 'done',
                    'report' => 'testReport',
                    'plugin' => null,
                    'segment' => '',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
            [ // end of idsite=2
            ],
            [ // end of idsite=3
            ],
        ];

        $this->assertEquals($expectedInvalidationsFound, $iteratedInvalidations);

        // automated check for no duplicates
        $invalidationDescs = [];
        foreach ($iteratedInvalidations as $group) {
            foreach ($group as $invalidation) {
                unset($invalidation['idarchive']);
                $invalidationDescs[] = implode('.', $invalidation);
            }
        }
        $uniqueInvalidationDescs = array_unique($invalidationDescs);

        $this->assertEquals($uniqueInvalidationDescs, $invalidationDescs, "Found duplicate archives being processed.");

        // check that segment hash 2 is no longer in the invalidations table
        $count = Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE name = ?', [
            'done' . $segmentHash2,
        ]);
        $this->assertEquals(0, $count);

        // simulate a second run after the first round being finished
        Db::query('DELETE FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE status = 1');

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1, 2, 3]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            $cronArchive,
            $archiveFilter
        );

        $iteratedInvalidations = [];
        while (true) {
            $next = $queueConsumer->getNextArchivesToProcess();
            if ($next === null) {
                break;
            }

            foreach ($next as &$item) {
                $this->simulateJobStart($item['idinvalidation']);

                unset($item['periodObj']);
                unset($item['idinvalidation']);
                unset($item['ts_invalidated']);
            }

            $iteratedInvalidations[] = $next;
        }

        $expectedInvalidationsFound = [
            [
                [
                    'idarchive' => '1',
                    'idsite' => '1',
                    'date1' => '2018-03-06',
                    'date2' => '2018-03-06',
                    'period' => '1',
                    'name' => 'done.Actions',
                    'report' => 'testReport',
                    'plugin' => 'Actions',
                    'segment' => '',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
                [
                    'idarchive' => '1',
                    'idsite' => '1',
                    'date1' => '2018-03-04',
                    'date2' => '2018-03-11',
                    'period' => '2',
                    'name' => 'done',
                    'report' => null,
                    'plugin' => null,
                    'segment' => '',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
            [
                [
                    'idarchive' => '1',
                    'idsite' => '1',
                    'date1' => '2018-03-04',
                    'date2' => '2018-03-11',
                    'period' => '2',
                    'name' => 'donec3afbf588c35606b9cd9ecd1ac781428',
                    'report' => null,
                    'plugin' => null,
                    'segment' => 'browserCode==IE;dimension1==val',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
            [],
            [], // end of idsite=1
            [], // end of idsite=2
            [], // end of idsite=3
        ];

        $this->assertEquals($expectedInvalidationsFound, $iteratedInvalidations);

        // automated check for no duplicates
        $invalidationDescs = [];
        foreach ($iteratedInvalidations as $group) {
            foreach ($group as $invalidation) {
                unset($invalidation['idarchive']);
                $invalidationDescs[] = implode('.', $invalidation);
            }
        }
        $uniqueInvalidationDescs = array_unique($invalidationDescs);

        $this->assertEquals($uniqueInvalidationDescs, $invalidationDescs, "Found duplicate archives being processed.");
    }

    public function testInvalidationsOfFailedArchivesAndPeriodsBuiltFromThemAreSkipped()
    {
        Fixture::createWebsite('2015-02-03');

        Rules::setBrowserTriggerArchiving(false);
        API::getInstance()->add('testegment', 'browserCode==IE', 1, true);
        Rules::setBrowserTriggerArchiving(true);
        $segmentHash = (new Segment('browserCode==IE', [1]))->getHash();

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();

        $queueConsumer = new QueueConsumer(
            new NullLogger(),
            new FixedSiteIds([1]),
            1,
            24,
            new Model(),
            new SegmentArchiving(),
            $cronArchive
        );

        $waitingUntil = Date::now()->addHour(1)->getDatetime();
        $retryPendingSince = Date::now()->subHour(1)->getDatetime();
        $this->insertArchiveFailures([
            // waiting for a retry
            ['date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID, 'attempts' => 1, 'ts_retry_after' => $waitingUntil],
            ['date1' => '2018-05-07', 'date2' => '2018-05-13', 'period' => Week::PERIOD_ID, 'attempts' => 2, 'ts_retry_after' => $waitingUntil],
            ['date1' => '2018-04-01', 'date2' => '2018-04-10', 'period' => Range::PERIOD_ID, 'attempts' => 1, 'ts_retry_after' => $waitingUntil],
            // given up
            ['date1' => '2018-06-05', 'date2' => '2018-06-05', 'period' => Day::PERIOD_ID, 'attempts' => 5, 'ts_retry_after' => $retryPendingSince],
            // retry delay passed
            ['date1' => '2018-03-08', 'date2' => '2018-03-08', 'period' => Day::PERIOD_ID, 'attempts' => 1, 'ts_retry_after' => $retryPendingSince],
        ]);

        $this->insertInvalidations([
            // skipped: duplicates of failed archives and periods built from them
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-05', 'date2' => '2018-03-11', 'period' => Week::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-01-01', 'date2' => '2018-12-31', 'period' => Year::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-10', 'period' => Range::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-05-07', 'date2' => '2018-05-13', 'period' => Week::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-05-01', 'date2' => '2018-05-31', 'period' => Month::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-04-01', 'date2' => '2018-04-10', 'period' => Range::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-06-05', 'date2' => '2018-06-05', 'period' => Day::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-06-01', 'date2' => '2018-06-30', 'period' => Month::PERIOD_ID],

            // processed: not built from a failed archive, or its retry delay passed
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-08', 'date2' => '2018-03-08', 'period' => Day::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-07', 'date2' => '2018-03-07', 'period' => Day::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-02-26', 'date2' => '2018-03-04', 'period' => Week::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-04-30', 'date2' => '2018-05-06', 'period' => Week::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-04-01', 'date2' => '2018-04-20', 'period' => Range::PERIOD_ID],
            ['name' => 'done.Actions', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID, 'report' => 'testReport'],
            ['name' => 'done' . $segmentHash, 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID],
        ]);

        $processed = [];
        while (null !== ($next = $queueConsumer->getNextArchivesToProcess())) {
            foreach ($next as $item) {
                $processed[] = implode(' ', [$item['name'], $item['period'], $item['date1'], $item['date2']]);

                // simulate a finished job, so it doesn't block higher periods as in progress
                Db::query('DELETE FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE idinvalidation = ?', [$item['idinvalidation']]);
            }
        }

        sort($processed);
        $this->assertSame([
            'done 1 2018-03-07 2018-03-07',
            'done 1 2018-03-08 2018-03-08',
            'done 2 2018-02-26 2018-03-04',
            'done 2 2018-04-30 2018-05-06',
            'done 5 2018-04-01 2018-04-20',
            'done.Actions 1 2018-03-06 2018-03-06',
            'done' . $segmentHash . ' 1 2018-03-06 2018-03-06',
        ], $processed);

        // skipped invalidations are kept on hold for a later run
        $this->assertEquals(10, Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE status = ?', [ArchiveInvalidator::INVALIDATION_STATUS_ON_HOLD]));
        $this->assertEquals(0, Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE status = ?', [ArchiveInvalidator::INVALIDATION_STATUS_QUEUED]));
    }

    public function testInvalidationAddedDuringTheRunForAFailedArchiveIsSkipped()
    {
        Fixture::createWebsite('2015-02-03');

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();
        $queueConsumer = new QueueConsumer(new NullLogger(), new FixedSiteIds([1]), 1, 24, new Model(), new SegmentArchiving(), $cronArchive);

        $this->insertArchiveFailures([
            ['date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID, 'attempts' => 1, 'ts_retry_after' => Date::now()->addHour(1)->getDatetime()],
        ]);
        $this->insertInvalidations([
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-08', 'date2' => '2018-03-08', 'period' => Day::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-07', 'date2' => '2018-03-07', 'period' => Day::PERIOD_ID],
        ]);

        $processed = [];
        $next = $queueConsumer->getNextArchivesToProcess();
        $this->assertIsArray($next);
        $processed[] = $next[0]['date1'];
        Db::query('DELETE FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE idinvalidation = ?', [$next[0]['idinvalidation']]);

        // eg invalidated again by a user while archiving runs
        $this->insertInvalidations([
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID],
        ]);

        while (null !== ($next = $queueConsumer->getNextArchivesToProcess())) {
            foreach ($next as $item) {
                $processed[] = $item['date1'];
                Db::query('DELETE FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE idinvalidation = ?', [$item['idinvalidation']]);
            }
        }

        // the new invalidation is dropped, the archive already waits on hold
        $this->assertSame(['2018-03-08', '2018-03-07'], $processed);
        $this->assertEquals([['status' => ArchiveInvalidator::INVALIDATION_STATUS_ON_HOLD]], Db::fetchAll('SELECT status FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE date1 = ?', ['2018-03-06']));
    }

    public function testFailureRecordedByAnotherArchiverIsRespected()
    {
        Fixture::createWebsite('2015-02-03');

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();
        $archiverA = new QueueConsumer(new NullLogger(), new FixedSiteIds([1]), 1, 24, new Model(), new SegmentArchiving(), $cronArchive);
        $archiverB = new QueueConsumer(new NullLogger(), new FixedSiteIds([1]), 1, 25, new Model(), new SegmentArchiving(), $cronArchive);

        $this->insertInvalidations([
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-08', 'date2' => '2018-03-08', 'period' => Day::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-07', 'date2' => '2018-03-07', 'period' => Day::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-05', 'date2' => '2018-03-11', 'period' => Week::PERIOD_ID],
            ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID],
        ]);

        // both archivers are working on the site, archiver B has already loaded what to skip
        $batchB = $archiverB->getNextArchivesToProcess();
        $batchA = $archiverA->getNextArchivesToProcess();
        $this->assertIsArray($batchB);
        $this->assertIsArray($batchA);
        $this->assertSame('2018-03-08', $batchB[0]['date1']);
        $this->assertSame('2018-03-07', $batchA[0]['date1']);

        // archiver A fails, records the failure and releases the invalidation
        (new ArchiveFailures())->recordFailure($batchA[0], 'error');
        (new Model())->releaseInProgressInvalidations([$batchA[0]['idinvalidation']]);

        // archiver B finishes its job and continues: it must neither retry the failed day nor archive the periods built from it
        Db::query('DELETE FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE idinvalidation = ?', [$batchB[0]['idinvalidation']]);
        $processed = [];
        while (null !== ($next = $archiverB->getNextArchivesToProcess())) {
            foreach ($next as $item) {
                $processed[] = $item['period'] . ' ' . $item['date1'];
                Db::query('DELETE FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE idinvalidation = ?', [$item['idinvalidation']]);
            }
        }

        $this->assertSame(['1 2018-03-06'], $processed);
    }

    public function testPluginInvalidationDeletedIfUsableArchiveExists()
    {
        Fixture::createWebsite('2015-02-03');

        // force archiving so we don't skip those without visits
        Piwik::addAction('Archiving.getIdSitesToArchiveWhenNoVisits', function (&$idSites) {
            $idSites[] = 1;
        });

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();

        $archiveFilter = $this->makeTestArchiveFilter();

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            $cronArchive,
            $archiveFilter
        );

        Date::$now = strtotime('2018-03-04 01:00:00');

        $invalidations = [
            ['idarchive' => 1, 'name' => "done.Actions", 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Month::PERIOD_ID, 'report' => null],
        ];

        shuffle($invalidations);

        $this->insertInvalidations($invalidations);

        $usableArchive = ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'ts_archived' => Date::now()->getDatetime(), 'value' => 3.0];
        $this->insertArchive($usableArchive);

        $iteratedInvalidations = [];
        while (true) {
            $next = $queueConsumer->getNextArchivesToProcess();
            if ($next === null) {
                break;
            }

            foreach ($next as &$item) {
                $this->simulateJobStart($item['idinvalidation']);

                unset($item['periodObj']);
                unset($item['idinvalidation']);
                unset($item['ts_invalidated']);
            }

            $iteratedInvalidations[] = $next;
        }

        $expectedInvalidationsFound = [
            array(
                ['idarchive' => '1', 'idsite' => '1', 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => '3', 'name' => 'done', 'report' => null, 'plugin' => null, 'segment' => '', 'ts_started' => null, 'status' => '0', 'processing_host' => null, 'process_id' => null],
            ),
            array(),
        ];

        $this->assertEquals($expectedInvalidationsFound, $iteratedInvalidations, "Invalidations inserted:\n" . var_export($invalidations, true));

        // check that our plugin invalidation is no longer in the invalidations table
        $count = Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE name = ?', [
            "done.Actions",
        ]);
        $this->assertEquals(0, $count);
    }

    /**
     * @dataProvider getTestDataForQueuedCopyOfInProgressInvalidation
     */
    public function testQueuedCopyOfInProgressInvalidationIsOnlyDeletedIfOlderThanInProgressOne(array $invalidations, int $expectedQueuedCount)
    {
        Fixture::createWebsite('2015-02-03');

        // force archiving so we don't skip those without visits
        Piwik::addAction('Archiving.getIdSitesToArchiveWhenNoVisits', function (&$idSites) {
            $idSites[] = 1;
        });

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            $cronArchive,
            $this->makeTestArchiveFilter()
        );

        Date::$now = strtotime('2018-03-10 01:00:00');

        $this->insertInvalidations($invalidations);

        $iteratedInvalidations = [];
        while (true) {
            $next = $queueConsumer->getNextArchivesToProcess();
            if ($next === null) {
                break;
            }

            $iteratedInvalidations[] = $next;
        }

        // the queued copy is never started while the other one is in progress
        $this->assertEquals([[]], $iteratedInvalidations);

        $table = Common::prefixTable('archive_invalidations');
        $this->assertEquals(1, Db::fetchOne("SELECT COUNT(*) FROM $table WHERE status = 1"));
        $this->assertEquals($expectedQueuedCount, Db::fetchOne("SELECT COUNT(*) FROM $table WHERE status = 0"));
    }

    public function getTestDataForQueuedCopyOfInProgressInvalidation(): iterable
    {
        $inProgress = ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => '2018-03-10 00:50:00'];
        $queued = ['name' => 'done', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID];

        yield 'queued copy added after the in progress one is kept' => [
            'invalidations' => [$inProgress, $queued],
            'expectedQueuedCount' => 1,
        ];

        yield 'queued copy added before the in progress one is deleted' => [
            'invalidations' => [$queued, $inProgress],
            'expectedQueuedCount' => 0,
        ];
    }

    public function testSkipSegmentsToday()
    {
        Date::$now = strtotime('2018-03-04 01:00:00');

        Fixture::createWebsite('2015-02-03');

        Rules::setBrowserTriggerArchiving(false);
        API::getInstance()->add('testegment', 'browserCode==IE', false, true);
        API::getInstance()->add('testegment', 'browserCode==FF', false, true);
        Rules::setBrowserTriggerArchiving(true);

        // force archiving so we don't skip those without visits
        Piwik::addAction('Archiving.getIdSitesToArchiveWhenNoVisits', function (&$idSites) {
            $idSites[] = 1;
        });

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();

        $archiveFilter = $this->makeTestArchiveFilter(null, null, null, false, true);

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            $cronArchive,
            $archiveFilter
        );

        $segmentHash1 = (new Segment('browserCode==IE', [1]))->getHash();
        $segmentHash2 = (new Segment('browserCode==FF', [1]))->getHash();

        $invalidations = [
            ['idarchive' => 1, 'name' => 'done' . $segmentHash1, 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 2, 'name' => 'done' . $segmentHash2, 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 3, 'name' => 'done' . $segmentHash1, 'idsite' => 1, 'date1' => '2018-03-03', 'date2' => '2018-03-03', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 4, 'name' => 'done' . $segmentHash2 . '.ExamplePlugin', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 5, 'name' => 'done' . $segmentHash1, 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => null],
            ['idarchive' => 6, 'name' => 'done' . $segmentHash1, 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-31', 'period' => Range::PERIOD_ID, 'report' => null],
            ['idarchive' => 7, 'name' => 'done' . $segmentHash2, 'idsite' => 1, 'date1' => '2018-02-02', 'date2' => '2018-03-04', 'period' => Range::PERIOD_ID, 'report' => null],
            ['idarchive' => 8, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 9, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-03', 'period' => Range::PERIOD_ID, 'report' => null],
        ];
        shuffle($invalidations);

        $this->insertInvalidations($invalidations);

        $iteratedInvalidations = [];
        while (true) {
            $next = $queueConsumer->getNextArchivesToProcess();
            if ($next === null) {
                break;
            }

            foreach ($next as &$item) {
                Db::query("UPDATE " . Common::prefixTable('archive_invalidations') . " SET status = 1 WHERE idinvalidation = ?", [$item['idinvalidation']]);

                unset($item['periodObj']);
                unset($item['idinvalidation']);
                unset($item['ts_invalidated']);
            }

            $iteratedInvalidations[] = $next;
        }

        $expectedInvalidationsFound = [
            [
                [
                    'idarchive' => '8',
                    'idsite' => '1',
                    'date1' => '2018-03-04',
                    'date2' => '2018-03-04',
                    'period' => '1',
                    'name' => 'done',
                    'report' => null,
                    'plugin' => null,
                    'segment' => '',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
                [
                    'idarchive' => '3',
                    'idsite' => '1',
                    'date1' => '2018-03-03',
                    'date2' => '2018-03-03',
                    'period' => '1',
                    'name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc',
                    'report' => null,
                    'plugin' => null,
                    'segment' => 'browserCode==IE',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
            [
                [
                    'idarchive' => '9',
                    'idsite' => '1',
                    'date1' => '2018-03-01',
                    'date2' => '2018-03-03',
                    'period' => '5',
                    'name' => 'done',
                    'report' => null,
                    'plugin' => null,
                    'segment' => '',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
            [
                [
                    'idarchive' => '7',
                    'idsite' => '1',
                    'date1' => '2018-02-02',
                    'date2' => '2018-03-04',
                    'period' => '5',
                    'name' => 'done3736b708e4d20cfc10610e816a1b2341',
                    'report' => null,
                    'plugin' => null,
                    'segment' => 'browserCode==FF',
                    'ts_started' => null,
                    'status' => '0',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
            [// end of idsite=1
            ],
        ];

        $this->assertEquals($expectedInvalidationsFound, $iteratedInvalidations);

        // automated check for no duplicates
        $invalidationDescs = [];
        foreach ($iteratedInvalidations as $group) {
            foreach ($group as $invalidation) {
                unset($invalidation['idarchive']);
                $invalidationDescs[] = implode('.', $invalidation);
            }
        }
        $uniqueInvalidationDescs = array_unique($invalidationDescs);

        $this->assertEquals($uniqueInvalidationDescs, $invalidationDescs, "Found duplicate archives being processed.");
    }

    /**
     * @dataProvider getAllPeriods
     */
    public function testSkipSegmentsTodayShouldSkipAllSegmentInvalidationsIfPeriodBeginsToday(string $periodType)
    {
        if ($periodType === 'range') {
            $period = Factory::build($periodType, '2018-03-04,2018-04-03');
        } else {
            $period = Factory::build($periodType, '2018-03-04');
        }

        Date::$now = strtotime($period->getDateStart()->toString() . ' 01:00:00');

        Fixture::createWebsite('2015-02-03');

        Rules::setBrowserTriggerArchiving(false);
        API::getInstance()->add('testegment', 'browserCode==IE', false, true);
        Rules::setBrowserTriggerArchiving(true);

        // force archiving so we don't skip those without visits
        Piwik::addAction('Archiving.getIdSitesToArchiveWhenNoVisits', function (&$idSites) {
            $idSites[] = 1;
        });

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();

        $archiveFilter = $this->makeTestArchiveFilter(null, null, null, false, true);

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            $cronArchive,
            $archiveFilter
        );

        $segmentHash1 = (new Segment('browserCode==IE', [1]))->getHash();

        $invalidations = [
            ['idarchive' => 1, 'name' => 'done' . $segmentHash1, 'idsite' => 1, 'date1' => $period->getDateStart()->toString(), 'date2' => $period->getDateEnd()->toString(), 'period' => $period::PERIOD_ID, 'report' => null],
        ];

        $this->insertInvalidations($invalidations);

        self::assertEmpty($queueConsumer->getNextArchivesToProcess());
    }

    public function getAllPeriods()
    {
        return [
            ['day'],
            ['week'],
            ['month'],
            ['year'],
            ['range'],
        ];
    }

    /**
     * @dataProvider getTestDataForFilteredRun
     */
    public function testFilteredRunFetchesFirstMatchingInvalidationDirectly(array $filterOptions, int $expectedIdArchive)
    {
        Date::$now = strtotime('2020-06-01 01:00:00');

        Fixture::createWebsite('2015-02-03');

        Rules::setBrowserTriggerArchiving(false);
        $idSegment = API::getInstance()->add('testsegment', 'browserCode==FF', null, true);
        Rules::setBrowserTriggerArchiving(true);
        $segmentHash = (new Segment('browserCode==FF', [1]))->getHash();

        // newer invalidations that none of the filters match
        $invalidations = [];
        $date = Date::factory('2020-01-01');
        for ($i = 0; $i < 100; $i++) {
            $invalidations[] = ['name' => 'done', 'idsite' => 1, 'date1' => $date->toString(), 'date2' => $date->toString(), 'period' => Day::PERIOD_ID];
            $date = $date->addDay(1);
        }
        $invalidations[] = ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2019-01-01', 'date2' => '2019-01-31', 'period' => Month::PERIOD_ID];
        $invalidations[] = ['idarchive' => 2, 'name' => 'done' . $segmentHash, 'idsite' => 1, 'date1' => '2018-01-15', 'date2' => '2018-01-15', 'period' => Day::PERIOD_ID];
        $this->insertInvalidations($invalidations);

        $archiveFilter = new CronArchive\ArchiveFilter();
        $archiveFilter->setRestrictToDateRange($filterOptions['dateRange'] ?? false);
        $archiveFilter->setRestrictToPeriods($filterOptions['periods'] ?? '');
        if (!empty($filterOptions['forceSegment'])) {
            $archiveFilter->setSegmentsToForceFromSegmentIds([$idSegment]);
        }

        $model = new class extends Model {
            public int $fetchCount = 0;

            public function getNextInvalidatedArchive($idSite, $archivingStartTime, $idInvalidationsToExclude = null, $useLimit = true, ?CronArchive\ArchiveFilter $archiveFilter = null)
            {
                ++$this->fetchCount;
                return parent::getNextInvalidatedArchive($idSite, $archivingStartTime, $idInvalidationsToExclude, $useLimit, $archiveFilter);
            }
        };

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();

        $queueConsumer = new QueueConsumer(
            new NullLogger(),
            new FixedSiteIds([1]),
            1,
            24,
            $model,
            new SegmentArchiving(),
            $cronArchive,
            $archiveFilter
        );

        $next = $queueConsumer->getNextArchivesToProcess();

        $this->assertCount(1, $next);
        $this->assertEquals($expectedIdArchive, $next[0]['idarchive']);
        $this->assertSame(1, $model->fetchCount);

        // non-matching invalidations are left untouched
        $queued = Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE status = 0');
        $this->assertEquals(101, $queued);
    }

    public function getTestDataForFilteredRun(): iterable
    {
        yield 'date range' => [['dateRange' => '2019-01-01,2019-01-31'], 1];
        yield 'periods' => [['periods' => 'month'], 1];
        yield 'segments' => [['forceSegment' => true], 2];
    }

    /**
     * @dataProvider getTestDataForFilteredRunMatchesPhpOnlyFiltering
     */
    public function testFilteredRunProcessesSameInvalidationsAsPhpOnlyFiltering(array $filterOptions)
    {
        Date::$now = strtotime('2020-06-01 01:00:00');

        Fixture::createWebsite('2015-02-03');

        Rules::setBrowserTriggerArchiving(false);
        $idSegment = API::getInstance()->add('ff', 'browserCode==FF', null, true);
        API::getInstance()->add('ie', 'browserCode==IE', null, true);
        API::getInstance()->add('not auto archived', 'browserCode==CH', null, false);
        Rules::setBrowserTriggerArchiving(true);

        $hashes = [
            '',
            (new Segment('browserCode==FF', [1]))->getHash(),
            (new Segment('browserCode==IE', [1]))->getHash(),
            (new Segment('browserCode==CH', [1]))->getHash(),
            md5('unknown segment'),
        ];
        $periods = [
            [Day::PERIOD_ID, '2020-01-10', '2020-01-10'],
            [Week::PERIOD_ID, '2020-01-06', '2020-01-12'],
            [Month::PERIOD_ID, '2020-01-01', '2020-01-31'],
            [Year::PERIOD_ID, '2019-01-01', '2019-12-31'],
            [Range::PERIOD_ID, '2019-12-20', '2020-01-05'],
            [Day::PERIOD_ID, '2015-01-01', '2015-01-01'], // before site creation
        ];

        // idarchive is used as a tag to identify each invalidation across both runs
        $invalidations = [];
        foreach ($periods as [$period, $date1, $date2]) {
            foreach ($hashes as $hash) {
                foreach ([null, 'ExamplePlugin'] as $plugin) {
                    $invalidations[] = [
                        'idarchive' => count($invalidations) + 1,
                        'name' => 'done' . $hash . ($plugin ? '.' . $plugin : ''),
                        'idsite' => 1,
                        'date1' => $date1,
                        'date2' => $date2,
                        'period' => $period,
                        'report' => $plugin ? 'getExampleReport' : null,
                    ];
                }
            }
        }

        $archiveFilter = new CronArchive\ArchiveFilter();
        $archiveFilter->setRestrictToDateRange($filterOptions['dateRange'] ?? false);
        $archiveFilter->setRestrictToPeriods($filterOptions['periods'] ?? '');
        $archiveFilter->setDisableSegmentsArchiving($filterOptions['skipAllSegments'] ?? false);
        $archiveFilter->setForceReport($filterOptions['forceReport'] ?? null);
        if (!empty($filterOptions['forceSegment'])) {
            $archiveFilter->setSegmentsToForceFromSegmentIds([$idSegment]);
        }

        $phpOnlyModel = new class extends Model {
            public function getNextInvalidatedArchive($idSite, $archivingStartTime, $idInvalidationsToExclude = null, $useLimit = true, ?CronArchive\ArchiveFilter $archiveFilter = null)
            {
                return parent::getNextInvalidatedArchive($idSite, $archivingStartTime, $idInvalidationsToExclude, $useLimit);
            }
        };

        $this->insertInvalidations($invalidations);
        $expected = $this->consumeAllInvalidations($phpOnlyModel, $archiveFilter);

        Db::query('TRUNCATE ' . Common::prefixTable('archive_invalidations'));

        $this->insertInvalidations($invalidations);
        $actual = $this->consumeAllInvalidations(new Model(), $archiveFilter);

        $this->assertNotEmpty($expected);
        $this->assertSame($expected, $actual);
    }

    public function getTestDataForFilteredRunMatchesPhpOnlyFiltering(): iterable
    {
        yield 'no filter' => [[]];
        yield 'date range' => [['dateRange' => '2020-01-08,2020-01-31']];
        yield 'periods' => [['periods' => 'week,range']];
        yield 'skip all segments' => [['skipAllSegments' => true]];
        yield 'segments' => [['forceSegment' => true]];
        yield 'report' => [['forceReport' => 'ExamplePlugin.getExampleReport']];
        yield 'combined' => [['periods' => 'day,month', 'dateRange' => '2020-01-01,2020-01-31', 'forceSegment' => true]];
    }

    public function testMaxWebsitesToProcess()
    {
        Fixture::createWebsite('2021-11-16');
        Fixture::createWebsite('2021-11-16');
        Fixture::createWebsite('2021-11-16');

        // force archiving so we don't skip those without visits
        Piwik::addAction('Archiving.getIdSitesToArchiveWhenNoVisits', function (&$idSites) {
            $idSites[] = 1;
            $idSites[] = 2;
            $idSites[] = 3;
        });

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();

        $archiveFilter = $this->makeTestArchiveFilter();

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1, 2, 3]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            $cronArchive,
            $archiveFilter
        );
        $this->assertNull($queueConsumer->setMaxSitesToProcess());
        $this->assertEquals(1, $queueConsumer->setMaxSitesToProcess(1));

        $invalidations = [
            ['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2021-11-16', 'date2' => '2021-11-16', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 2, 'name' => 'done', 'idsite' => 2, 'date1' => '2021-11-16', 'date2' => '2021-11-16', 'period' => Week::PERIOD_ID, 'report' => null],
            ['idarchive' => 3, 'name' => 'done', 'idsite' => 3, 'date1' => '2021-11-16', 'date2' => '2021-11-16', 'period' => Month::PERIOD_ID, 'report' => null],
        ];

        $this->insertInvalidations($invalidations);

        Config::getInstance()->General['enabled_periods_API'] = 'day,week,range';

        $iteratedInvalidations = [];
        while (true) {
            $next = $queueConsumer->getNextArchivesToProcess();
            if ($next === null) {
                break;
            }
            if (empty($next)) {
                continue;
            }

            foreach ($next as &$item) {
                $this->simulateJobStart($item['idinvalidation']);

                unset($item['periodObj']);
                unset($item['idinvalidation']);
                unset($item['ts_invalidated']);
            }

            $iteratedInvalidations[] = $next;
        }

        $expectedInvalidationsFound = [
            [
                [
                    'idarchive' => '1',
                    'name' => 'done',
                    'idsite' => '1',
                    'date1' => '2021-11-16',
                    'date2' => '2021-11-16',
                    'period' => '1',
                    'ts_started' => null,
                    'status' => '0',
                    'report' => null,
                    'plugin' => null,
                    'segment' => '',
                    'processing_host' => null,
                    'process_id' => null,
                ],
            ],
        ];

        $this->assertEquals($expectedInvalidationsFound, $iteratedInvalidations, "Invalidations inserted:\n" . var_export($invalidations, true));
    }

    private function makeTestArchiveFilter(
        $restrictToDateRange = null,
        $restrictToPeriods = null,
        $segmentsToForce = null,
        $disableSegmentsArchiving = false,
        $skipSegmentsToday = false
    ) {
        $archiveFilter = new CronArchive\ArchiveFilter();
        if ($restrictToDateRange) {
            $archiveFilter->setRestrictToDateRange();
        }
        $archiveFilter->setDisableSegmentsArchiving($disableSegmentsArchiving);
        if ($restrictToPeriods) {
            $archiveFilter->setRestrictToPeriods($restrictToPeriods);
        }
        if ($segmentsToForce) {
            $archiveFilter->setSegmentsToForceFromSegmentIds($segmentsToForce);
        }
        if ($skipSegmentsToday) {
            $archiveFilter->setSkipSegmentsForToday(true);
        }
        return $archiveFilter;
    }

    /**
     * Invalidations a killed process left in progress hold back only the longer periods of their own report. Once timed
     * out, they are released here as core:archive does without the archive failures table, and processed like the others.
     */
    public function testSingleReportsLeftInProgressByAKilledProcess()
    {
        Fixture::createWebsite('2015-02-03');

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();

        $this->insertInvalidations([
            // killed just now
            ['idarchive' => 1, 'name' => 'done.Transitions', 'idsite' => 1, 'date1' => '2018-03-06', 'date2' => '2018-03-06', 'period' => Day::PERIOD_ID, 'report' => 'Transitions_1_pageviews', 'status' => 1, 'ts_started' => Date::now()->getDatetime()],
            ['idarchive' => 2, 'name' => 'done.Transitions', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => 'Transitions_1_pageviews'],
            ['idarchive' => 3, 'name' => 'done.Actions', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => 'Actions_hits'],
            // killed two days ago
            ['idarchive' => 4, 'name' => 'done.Actions', 'idsite' => 1, 'date1' => '2018-03-07', 'date2' => '2018-03-07', 'period' => Day::PERIOD_ID, 'report' => 'Actions_hits', 'status' => 1, 'ts_started' => Date::now()->subDay(2)->getDatetime()],
            ['idarchive' => 5, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-01', 'date2' => '2018-03-31', 'period' => Month::PERIOD_ID, 'report' => null],
        ]);

        $model = new Model();
        $this->assertEquals(1, $model->resetFailedArchivingJobs());

        $queueConsumer = new QueueConsumer(
            new NullLogger(),
            new FixedSiteIds([1]),
            3,
            24,
            $model,
            new SegmentArchiving(),
            $cronArchive,
            $this->makeTestArchiveFilter()
        );

        $this->assertSame([4, 5, 3], $this->consumeInvalidations($queueConsumer));
        $this->assertEquals(
            ['1', '2'],
            array_column(Db::fetchAll('SELECT idarchive FROM ' . Common::prefixTable('archive_invalidations') . ' ORDER BY idarchive'), 'idarchive')
        );
    }

    /**
     * The archive of a period with today built for all plugins before a single report's days were archived again
     * holds the report's previous data of these days.
     */
    public function testASingleReportOfAPeriodWithTodayIsArchivedAgainAlthoughARecentArchiveExists()
    {
        Fixture::createWebsite('2015-02-03');

        // force archiving so we don't skip those without visits
        Piwik::addAction('Archiving.getIdSitesToArchiveWhenNoVisits', function (&$idSites) {
            $idSites[] = 1;
        });

        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();

        Date::$now = strtotime('2018-03-04 01:00:00');

        $this->insertInvalidations([
            ['idarchive' => 1, 'name' => 'done.Actions', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'report' => null],
            ['idarchive' => 2, 'name' => 'done.Actions', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'report' => 'Actions_hits'],
        ]);
        $this->insertArchive(['idarchive' => 1, 'name' => 'done', 'idsite' => 1, 'date1' => '2018-03-04', 'date2' => '2018-03-04', 'period' => Day::PERIOD_ID, 'ts_archived' => Date::now()->getDatetime(), 'value' => 3.0]);

        $queueConsumer = new QueueConsumer(
            new NullLogger(),
            new FixedSiteIds([1]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            $cronArchive,
            $this->makeTestArchiveFilter()
        );

        // the plugin's invalidation is deleted, as before
        $this->assertSame([2], $this->consumeInvalidations($queueConsumer));
        $this->assertEquals(0, Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('archive_invalidations')));
    }

    /**
     * Fetches archives as core:archive does, finishing each before the next fetch, until no site is left.
     *
     * @return int[] the idarchive of the processed invalidations
     */
    private function consumeInvalidations(QueueConsumer $queueConsumer): array
    {
        $processed = [];
        for ($i = 0; $i < 100; $i++) {
            $next = $queueConsumer->getNextArchivesToProcess();
            if ($next === null) {
                return $processed;
            }

            foreach ($next as $item) {
                $processed[] = (int) $item['idarchive'];
                Db::query('DELETE FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE idinvalidation = ?', [$item['idinvalidation']]);
            }
        }

        $this->fail('Consumer did not finish');
    }

    /**
     * Runs a consumer until the site is done and returns the tags (idarchive) of the processed invalidations.
     *
     * @return int[]
     */
    private function consumeAllInvalidations(Model $model, CronArchive\ArchiveFilter $archiveFilter): array
    {
        $cronArchive = $this->getMockCronArchive();
        $cronArchive->init();

        $queueConsumer = new QueueConsumer(
            new NullLogger(),
            new FixedSiteIds([1]),
            3,
            24,
            $model,
            new SegmentArchiving(),
            $cronArchive,
            $archiveFilter
        );

        $processed = [];
        for ($i = 0; $i < 1000; $i++) {
            $next = $queueConsumer->getNextArchivesToProcess();
            if ($next === null) {
                sort($processed);
                return $processed;
            }

            foreach ($next as $invalidation) {
                $processed[] = (int) $invalidation['idarchive'];
            }

            // finish the jobs, so they don't block higher periods
            if (!empty($next)) {
                $model->deleteInvalidations($next);
            }
        }

        $this->fail('Consumer did not finish');
    }

    private function insertInvalidations(array $invalidations)
    {
        $now = Date::now()->getDatetime();

        $table = Common::prefixTable('archive_invalidations');
        foreach ($invalidations as $inv) {
            $bind = [
                $inv['idarchive'] ?? null,
                $inv['name'],
                $inv['idsite'],
                $inv['date1'],
                $inv['date2'],
                $inv['period'],
                isset($inv['ts_invalidated']) ? $inv['ts_invalidated'] : $now,
                $inv['report'] ?? null,
                $inv['status'] ?? 0,
                $inv['ts_started'] ?? null,
            ];
            Db::query("INSERT INTO `$table` (idarchive, name, idsite, date1, date2, period, ts_invalidated, report, status, ts_started)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", $bind);
        }
    }

    /**
     * @param list<array{period: int, date1: string, date2: string, attempts: int, ts_retry_after: string}> $failures
     */
    private function insertArchiveFailures(array $failures)
    {
        $table = Common::prefixTable('archive_failures');
        foreach ($failures as $failure) {
            Db::query(
                "INSERT INTO `$table` (idsite, name, period, date1, date2, archive_hash, attempts, ts_first_failed, ts_last_failed, ts_retry_after)
                      VALUES (1, 'done', ?, ?, ?, ?, ?, ?, ?, ?)",
                [$failure['period'], $failure['date1'], $failure['date2'], md5('done|'), $failure['attempts'], Date::now()->getDatetime(), Date::now()->getDatetime(), $failure['ts_retry_after']]
            );
        }
    }

    private function insertArchive(array $archive)
    {
        $table = ArchiveTableCreator::getNumericTable(Date::now(), true);

        $bind = [
            $archive['idarchive'],
            $archive['name'],
            $archive['idsite'],
            $archive['date1'],
            $archive['date2'],
            $archive['period'],
            $archive['ts_archived'],
            $archive['value'],
        ];

        Db::query("INSERT INTO `$table` (idarchive, name, idsite, date1, date2, period, ts_archived, value)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)", $bind);
    }

    public function testUsableArchiveExistsReturnsTrueIfDateRangeHasVisitsAndPeriodIncludesTodayAndExistingArchiveIsRecent()
    {
        $this->setUpSiteAndTrackVisit();

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            new CronArchive(),
            $this->makeTestArchiveFilter()
        );

        $invalidation = [
            'idsite' => 1,
            'period' => Week::PERIOD_ID,
            'date1' => '2020-03-30',
            'date2' => '2020-04-05',
            'name' => 'done',
            'segment' => '',
        ];

        $tsArchived = Date::factory('now')->subSeconds(100)->getDatetime();

        $archiveTable = ArchiveTableCreator::getNumericTable(Date::factory('2020-03-30'), true);
        Db::query("INSERT INTO $archiveTable (idarchive, idsite, period, date1, date2, name, value, ts_archived) VALUES (?, ?, ?, ?, ?, ?, ?, ?)", [
            1, 1,2, '2020-03-30', '2020-04-05', 'done', ArchiveWriter::DONE_OK, $tsArchived,
        ]);

        $result = $queueConsumer->usableArchiveExists($invalidation);
        $this->assertEquals([true, '2020-04-04 23:58:20'], $result);
    }

    public function testUsableArchiveExistsReturnsTrueIfPeriodIncludesTodayAndExistingPluginArchiveIsRecent()
    {
        $this->setUpSiteAndTrackVisit();

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            new CronArchive(),
            $this->makeTestArchiveFilter()
        );

        $segmentHash = (new Segment('browserCode==IE', [1]))->getHash();

        $invalidation = [
            'idsite' => 1,
            'period' => Week::PERIOD_ID,
            'date1' => '2020-03-30',
            'date2' => '2020-04-05',
            'name' => 'done' . $segmentHash . '.ExamplePlugin',
            'segment' => 'browserCode==IE',
            'plugin' => 'ExamplePlugin',
        ];

        $tsArchived = Date::factory('now')->subSeconds(100)->getDatetime();

        $archiveTable = ArchiveTableCreator::getNumericTable(Date::factory('2020-03-30'), true);
        Db::query("INSERT INTO $archiveTable (idarchive, idsite, period, date1, date2, name, value, ts_archived) VALUES (?, ?, ?, ?, ?, ?, ?, ?)", [
            1, 1,2, '2020-03-30', '2020-04-05', 'done' . $segmentHash . '.ExamplePlugin', ArchiveWriter::DONE_PARTIAL, $tsArchived,
        ]);

        $result = $queueConsumer->usableArchiveExists($invalidation);
        $this->assertEquals([true, '2020-04-04 23:58:20'], $result);
    }

    public function testUsableArchiveExistsReturnsTrueIfPeriodIncludesTodayAndExistingPluginArchiveIsRecentAndContainsRequestedReport()
    {
        $this->setUpSiteAndTrackVisit();

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            new CronArchive(),
            $this->makeTestArchiveFilter()
        );

        $segmentHash = (new Segment('browserCode==IE', [1]))->getHash();

        $invalidation = [
            'idsite'  => 1,
            'period'  => Week::PERIOD_ID,
            'date1'   => '2020-03-30',
            'date2'   => '2020-04-05',
            'name'    => 'done' . $segmentHash . '.ExamplePlugin',
            'segment' => 'browserCode==IE',
            'plugin'  => 'ExamplePlugin',
            'report'  => 'ExamplePlugin_metric',
        ];

        $tsArchived = Date::factory('now')->subSeconds(100)->getDatetime();

        $archiveTable = ArchiveTableCreator::getNumericTable(Date::factory('2020-03-30'), true);
        Db::query("INSERT INTO $archiveTable (idarchive, idsite, period, date1, date2, name, value, ts_archived) VALUES (?, ?, ?, ?, ?, ?, ?, ?)", [
            1, 1, 2, '2020-03-30', '2020-04-05', 'done' . $segmentHash . '.ExamplePlugin', ArchiveWriter::DONE_PARTIAL, $tsArchived,
        ]);
        Db::query("INSERT INTO $archiveTable (idarchive, idsite, period, date1, date2, name, value, ts_archived) VALUES (?, ?, ?, ?, ?, ?, ?, ?)", [
            1, 1, 2, '2020-03-30', '2020-04-05', 'ExamplePlugin_metric', 10, $tsArchived,
        ]);

        $result = $queueConsumer->usableArchiveExists($invalidation);
        $this->assertEquals([true, '2020-04-04 23:58:20'], $result);
    }

    public function testUsableArchiveExistsReturnsFalseIfPeriodIncludesTodayAndExistingPluginArchiveIsRecentButDoesNotContainRequestedReport()
    {
        $this->setUpSiteAndTrackVisit();

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            new CronArchive(),
            $this->makeTestArchiveFilter()
        );

        $segmentHash = (new Segment('browserCode==IE', [1]))->getHash();

        $invalidation = [
            'idsite'  => 1,
            'period'  => Week::PERIOD_ID,
            'date1'   => '2020-03-30',
            'date2'   => '2020-04-05',
            'name'    => 'done' . $segmentHash . '.ExamplePlugin',
            'segment' => 'browserCode==IE',
            'plugin'  => 'ExamplePlugin',
            'report'  => 'ExamplePlugin_metric',
        ];

        $tsArchived = Date::factory('now')->subSeconds(100)->getDatetime();

        $archiveTable = ArchiveTableCreator::getNumericTable(Date::factory('2020-03-30'), true);
        Db::query("INSERT INTO $archiveTable (idarchive, idsite, period, date1, date2, name, value, ts_archived) VALUES (?, ?, ?, ?, ?, ?, ?, ?)", [
            1, 1, 2, '2020-03-30', '2020-04-05', 'done' . $segmentHash . '.ExamplePlugin', ArchiveWriter::DONE_PARTIAL, $tsArchived,
        ]);
        Db::query("INSERT INTO $archiveTable (idarchive, idsite, period, date1, date2, name, value, ts_archived) VALUES (?, ?, ?, ?, ?, ?, ?, ?)", [
            1, 1, 2, '2020-03-30', '2020-04-05', 'ExamplePlugin_metric2', 10, $tsArchived,
        ]);

        $result = $queueConsumer->usableArchiveExists($invalidation);
        $this->assertEquals([false, '2020-04-04 23:58:20'], $result);
    }

    public function testUsableArchiveExistsReturnsTrueIfPeriodIncludesTodayAndExistingFullArchiveIsRecentEvenIfItDoesNotContainRequestedReport()
    {
        $this->setUpSiteAndTrackVisit();

        $queueConsumer = new QueueConsumer(
            StaticContainer::get(LoggerInterface::class),
            new FixedSiteIds([1]),
            3,
            24,
            new Model(),
            new SegmentArchiving(),
            new CronArchive(),
            $this->makeTestArchiveFilter()
        );

        $invalidation = [
            'idsite'  => 1,
            'period'  => Week::PERIOD_ID,
            'date1'   => '2020-03-30',
            'date2'   => '2020-04-05',
            'name'    => 'done.ExamplePlugin',
            'segment' => '',
            'plugin'  => 'ExamplePlugin',
            'report'  => 'ExamplePlugin_metric',
        ];

        $tsArchived = Date::factory('now')->subSeconds(100)->getDatetime();

        $archiveTable = ArchiveTableCreator::getNumericTable(Date::factory('2020-03-30'), true);
        Db::query("INSERT INTO $archiveTable (idarchive, idsite, period, date1, date2, name, value, ts_archived) VALUES (?, ?, ?, ?, ?, ?, ?, ?)", [
            1, 1, 2, '2020-03-30', '2020-04-05', 'done', ArchiveWriter::DONE_OK, $tsArchived,
        ]);

        $result = $queueConsumer->usableArchiveExists($invalidation);
        $this->assertEquals([true, '2020-04-04 23:58:20'], $result);
    }

    private function setUpSiteAndTrackVisit($visitDateTime = '2020-04-05 10:34:00')
    {
        $idSite = Fixture::createWebsite('2015-02-03');

        Date::$now = strtotime('2020-04-05');

        $t = Fixture::getTracker($idSite, $visitDateTime);
        $t->setUrl('http://whatever.com');
        Fixture::checkResponse($t->doTrackPageView('test title'));
    }

    /**
     * @dataProvider getTestDataForHasIntersectingPeriod
     */
    public function testHasIntersectingPeriod($archivesToProcess, $invalidatedArchive, $expected)
    {
        $periods = array_flip(Piwik::$idPeriods);
        foreach ($archivesToProcess as &$archive) {
            $periodLabel = $periods[$archive['period']];
            $archive['periodObj'] = Factory::build($periodLabel, $archive['date1']);
        }

        $periodLabel = $periods[$invalidatedArchive['period']];
        $invalidatedArchive['periodObj'] = Factory::build($periodLabel, $invalidatedArchive['date1']);

        $actual = QueueConsumer::hasIntersectingPeriod($archivesToProcess, $invalidatedArchive);
        $this->assertEquals($expected, $actual);
    }

    public function getTestDataForHasIntersectingPeriod()
    {
        return [
            // no intersecting periods
            [
                [
                    ['period' => Day::PERIOD_ID, 'date1' => '2020-03-04', 'date2' => '2020-03-04'],
                    ['period' => Month::PERIOD_ID, 'date1' => '2020-04-01', 'date2' => '2020-04-30'],
                    ['period' => Day::PERIOD_ID, 'date1' => '2020-03-15', 'date2' => '2020-03-15', 'segment' => 'pageUrl==abc'],
                ],
                ['period' => Day::PERIOD_ID, 'date1' => '2020-03-05', 'date2' => '2020-03-05'],
                false,
            ],

            // intersecting periods
            [
                [
                    ['period' => Day::PERIOD_ID, 'date1' => '2020-03-04', 'date2' => '2020-03-04'],
                    ['period' => Month::PERIOD_ID, 'date1' => '2020-04-01', 'date2' => '2020-04-30'],
                    ['period' => Day::PERIOD_ID, 'date1' => '2020-03-15', 'date2' => '2020-03-15', 'segment' => 'pageUrl==abc'],
                ],
                ['period' => Week::PERIOD_ID, 'date1' => '2020-03-02', 'date2' => '2020-03-08'],
                true,
            ],

            // all same period, different segments
            [
                [
                    ['period' => Day::PERIOD_ID, 'date1' => '2020-03-15', 'date2' => '2020-03-15', 'segment' => 'pageUrl==def'],
                    ['period' => Day::PERIOD_ID, 'date1' => '2020-03-15', 'date2' => '2020-03-15', 'segment' => 'pageUrl==ghi'],
                    ['period' => Day::PERIOD_ID, 'date1' => '2020-03-15', 'date2' => '2020-03-15', 'segment' => 'pageUrl==abc'],
                ],
                ['period' => Day::PERIOD_ID, 'date1' => '2020-03-15', 'date2' => '2020-03-15', 'segment' => 'pageUrl==lmn'],
                false,
            ],

            // all same period, all visits in one
            [
                [
                    ['period' => Day::PERIOD_ID, 'date1' => '2020-03-15', 'date2' => '2020-03-15', 'segment' => ''],
                ],
                ['period' => Day::PERIOD_ID, 'date1' => '2020-03-15', 'date2' => '2020-03-15', 'segment' => 'pageUrl==lmn'],
                true,
            ],

            // all same period, different segments, all visits in next
            [
                [
                    ['period' => Day::PERIOD_ID, 'date1' => '2020-03-15', 'date2' => '2020-03-15', 'segment' => 'pageUrl==def'],
                    ['period' => Day::PERIOD_ID, 'date1' => '2020-03-15', 'date2' => '2020-03-15', 'segment' => 'pageUrl==ghi'],
                    ['period' => Day::PERIOD_ID, 'date1' => '2020-03-15', 'date2' => '2020-03-15', 'segment' => 'pageUrl==abc'],
                ],
                ['period' => Day::PERIOD_ID, 'date1' => '2020-03-15', 'date2' => '2020-03-15'],
                true,
            ],
        ];
    }

    /**
     * @dataProvider getTestDataForShouldSkipArchiveBecauseLowerPeriodOrSegmentIsInProgress
     */
    public function testShouldSkipArchiveBecauseLowerPeriodOrSegmentIsInProgress($existingInvalidations, $archiveToProcess, $expected)
    {
        Fixture::createWebsite('2020-01-01 00:00:01');
        Fixture::createWebsite('2020-01-01 00:00:01');

        Rules::setBrowserTriggerArchiving(false);
        API::getInstance()->add('testegment', 'browserCode==IE', 0, true);
        API::getInstance()->add('testegment2', 'browserCode==FF', 0, true);
        Rules::setBrowserTriggerArchiving(true);

        $this->insertInvalidations($existingInvalidations);

        /** @var QueueConsumer $queueConsumer */
        $queueConsumer = $this->getQueueConsumerWithMocks();

        $periods = array_flip(Piwik::$idPeriods);

        if ('range' === $periods[$archiveToProcess['period']]) {
            $archiveToProcess['periodObj'] = Factory::build(
                $periods[$archiveToProcess['period']],
                $archiveToProcess['date1'] . ',' . $archiveToProcess['date2']
            );
        } else {
            $archiveToProcess['periodObj'] = Factory::build(
                $periods[$archiveToProcess['period']],
                $archiveToProcess['date1']
            );
        }

        $actual = $queueConsumer->shouldSkipArchiveBecauseLowerPeriodOrSegmentIsInProgress($archiveToProcess);
        $this->assertSame($expected, $actual);
    }

    public function getTestDataForShouldSkipArchiveBecauseLowerPeriodOrSegmentIsInProgress(): iterable
    {
        yield 'a single report in progress does not hold back the archive of all plugins of a period containing it' => [
            'existingInvalidations' => [
                ['name' => 'done.Actions', 'report' => 'testReport', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 1, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID],
            'expected' => null,
        ];

        // a range gets no invalidations of the single report, which would archive it again
        yield 'a single report in progress holds back the archive of all plugins of a range containing it' => [
            'existingInvalidations' => [
                ['name' => 'done.Actions', 'report' => 'testReport', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 1, 'date1' => '2020-03-01', 'date2' => '2020-03-10', 'period' => Range::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        yield 'a single report in progress does not hold back the archive of a plugin of the same period' => [
            'existingInvalidations' => [
                ['name' => 'done.Actions', 'report' => 'testReport', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done.Actions', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID],
            'expected' => null,
        ];

        yield 'a single report in progress holds back the same report of a period containing it' => [
            'existingInvalidations' => [
                ['name' => 'done.Actions', 'report' => 'testReport', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done.Actions', 'report' => 'testReport', 'idsite' => 1, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        // for example a crashed one, which is only released after archive_failure_recovery_timeout
        yield 'a single report in progress does not hold back another report of a period containing it' => [
            'existingInvalidations' => [
                ['name' => 'done.Actions', 'report' => 'testReport', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done.Actions', 'report' => 'otherReport', 'idsite' => 1, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID],
            'expected' => null,
        ];

        yield 'a single report in progress does not hold back the same report of another plugin' => [
            'existingInvalidations' => [
                ['name' => 'done.Transitions', 'report' => 'testReport', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done.Actions', 'report' => 'testReport', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID],
            'expected' => null,
        ];

        yield 'an archive of a plugin in progress holds back a single report of a period containing it' => [
            'existingInvalidations' => [
                ['name' => 'done.Transitions', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done.Actions', 'report' => 'testReport', 'idsite' => 1, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        yield 'an archive of all plugins in progress holds back a single report of a period containing it' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done.Actions', 'report' => 'testReport', 'idsite' => 1, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        yield 'different period and different idSite should not be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 3, 'date1' => '2022-03-04', 'date2' => '2022-03-04', 'period' => Day::PERIOD_ID],
            'expected' => null,
        ];

        yield 'same period, but different idSite should not be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 3, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID],
            'expected' => null,
        ];

        yield 'same day period should be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        yield 'week period should be detected as intersecting when day is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-02', 'date2' => '2020-03-08', 'period' => Week::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        yield 'month period should be detected as intersecting when day is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        yield 'year period should be detected as intersecting when day is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-01-01', 'date2' => '2020-12-31', 'period' => Year::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        yield 'same week period should be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-02', 'date2' => '2020-03-08', 'period' => Week::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-02', 'date2' => '2020-03-08', 'period' => Week::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = week, date = 2020-03-02)',
        ];

        yield 'day period should not be detected as intersecting when week is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-02', 'date2' => '2020-03-08', 'period' => Week::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID],
            'expected' => null,
        ];

        yield 'month period should be detected as intersecting when week is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-02', 'date2' => '2020-03-08', 'period' => Week::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = week, date = 2020-03-02)',
        ];

        yield 'year period should be detected as intersecting when week is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-02', 'date2' => '2020-03-08', 'period' => Week::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-01-01', 'date2' => '2020-12-31', 'period' => Year::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = week, date = 2020-03-02)',
        ];

        yield 'same month period should be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = month, date = 2020-03-01)',
        ];

        yield 'day period should not be detected as intersecting when month is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID],
            'expected' => null,
        ];

        yield 'week period should not be detected as intersecting when month is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-02', 'date2' => '2020-03-08', 'period' => Week::PERIOD_ID],
            'expected' => null,
        ];

        yield 'year period should be detected as intersecting when month is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-01-01', 'date2' => '2020-12-31', 'period' => Year::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = month, date = 2020-03-01)',
        ];

        yield 'same year period should be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-01-01', 'date2' => '2020-12-31', 'period' => Year::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-01-01', 'date2' => '2020-12-31', 'period' => Year::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = year, date = 2020-01-01)',
        ];

        yield 'day period should not be detected as intersecting when year is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-01-01', 'date2' => '2020-12-31', 'period' => Year::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID],
            'expected' => null,
        ];

        yield 'week period should not be detected as intersecting when year is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-01-01', 'date2' => '2020-12-31', 'period' => Year::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-02', 'date2' => '2020-03-08', 'period' => Week::PERIOD_ID],
            'expected' => null,
        ];

        yield 'month period should be detected as intersecting when year is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-01-01', 'date2' => '2020-12-31', 'period' => Year::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = month, date = 2020-03-01)',
        ];

        yield 'plugin and normal invalidation for same day period should be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done.Actions', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        // @todo is this needed?
        yield 'different plugin invalidations for same day period should be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done.VisitsSummary', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done.Actions', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        yield 'week period should be detected as intersecting when day is processed for a segment' => [
            'existingInvalidations' => [
                ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 5, 'date1' => '2020-03-02', 'date2' => '2020-03-08', 'period' => Week::PERIOD_ID, 'segment' => 'browserCode==IE'],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        yield 'plugin archive should be detected as intersecting when lower period is processed for a segment' => [
            'existingInvalidations' => [
                ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc.Actions', 'idsite' => 5, 'date1' => '2020-03-02', 'date2' => '2020-03-08', 'period' => Week::PERIOD_ID, 'segment' => 'browserCode==IE'],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        yield 'segment archiving during "all visits" archiving should not be detected as intersecting with same period' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'segment' => 'browserCode==IE'],
            'expected' => null,
        ];

        yield 'segment archiving for plugin during "all visits" archiving should not be detected as intersecting with same period' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc.VisitsSummary', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'segment' => 'browserCode==IE'],
            'expected' => null,
        ];

        yield 'segment archiving during "all visits" plugin archiving should not be detected as intersecting with same period' => [
            'existingInvalidations' => [
                ['name' => 'done.VisitsSummary', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'segment' => 'browserCode==IE'],
            'expected' => null,
        ];

        yield 'segment archiving for plugin during "all visits" plugin archiving should not be detected as intersecting with same period' => [
            'existingInvalidations' => [
                ['name' => 'done.VisitsSummary', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc.Actions', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'segment' => 'browserCode==IE'],
            'expected' => null,
        ];

        yield 'segment archiving during "all visits" archiving should not be detected as intersecting with lower period' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 1, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID, 'segment' => 'browserCode==IE'],
            'expected' => null,
        ];

        yield 'segment archiving during "all visits" archiving not should be detected as intersecting with different periods' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 1, 'date1' => '2020-04-01', 'date2' => '2020-04-30', 'period' => Month::PERIOD_ID, 'segment' => 'browserCode==IE'],
            'expected' => null,
        ];

        yield '"all visits" archiving, while running a segment should not be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID],
            'expected' => null,
        ];

        yield '"all visits" plugin archiving, while running a segment should not be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done.VisitsSummary', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID],
            'expected' => null,
        ];

        yield '"all visits" archiving with bigger period, while running a segment should not be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 1, 'date1' => '2020-03-01', 'date2' => '2020-03-31', 'period' => Month::PERIOD_ID],
            'expected' => null,
        ];

        yield 'same period, but different segments archiving should not be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done3736b708e4d20cfc10610e816a1b2341', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'segment' => 'browserCode==IE'],
            'expected' => null,
        ];

        yield 'segment archiving while an unknown segment is running should not be detected as intersecting' => [
            'existingInvalidations' => [
                ['name' => 'done00000000000000000000000000000000', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'segment' => 'browserCode==IE'],
            'expected' => null,
        ];

        yield 'week period should be detected as intersecting when plugin archive of same segment is processed for day' => [
            'existingInvalidations' => [
                ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc.Actions', 'idsite' => 1, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done5f4f9bafeda3443c3c2d4b2ef4dffadc', 'idsite' => 1, 'date1' => '2020-03-02', 'date2' => '2020-03-08', 'period' => Week::PERIOD_ID, 'segment' => 'browserCode==IE'],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        yield 'day period should not be detected as intersecting when range is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-03', 'date2' => '2020-03-05', 'period' => Range::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID],
            'expected' => null,
        ];

        yield 'range period should be detected as intersecting when day is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-04', 'period' => Day::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-03', 'date2' => '2020-03-05', 'period' => Range::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = day, date = 2020-03-04)',
        ];

        yield 'range period should be detected as intersecting when overlapping range is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-02', 'date2' => '2020-03-04', 'period' => Range::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-03', 'date2' => '2020-03-05', 'period' => Range::PERIOD_ID],
            'expected' => 'lower or same period in progress (period = range, date = 2020-03-02,2020-03-04)',
        ];

        yield 'range period should not be detected as intersecting when non-overlapping range is processed' => [
            'existingInvalidations' => [
                ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-01', 'date2' => '2020-03-02', 'period' => Range::PERIOD_ID, 'status' => 1, 'ts_started' => date('Y-m-d H:i:s')],
            ],
            'archiveToProcess' => ['name' => 'done', 'idsite' => 5, 'date1' => '2020-03-04', 'date2' => '2020-03-05', 'period' => Range::PERIOD_ID],
            'expected' => null,
        ];
    }

    private function getMockCronArchive()
    {
        return $this->getMockBuilder(CronArchive::class)
                     ->onlyMethods(['invalidateArchivedReportsForSitesThatNeedToBeArchivedAgain'])
                     ->getMock();
    }

    private function getQueueConsumerWithMocks()
    {
        $mockCronArchive = $this->getMockBuilder(CronArchive::class)
            ->disableOriginalConstructor()
            ->getMock();

        return new QueueConsumer(new NullLogger(), null, null, null, new Model(), new SegmentArchiving(), $mockCronArchive);
    }

    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);
        $fixture->createSuperUser = true;
    }

    private function simulateJobStart($idinvalidation)
    {
        Db::query("UPDATE " . Common::prefixTable('archive_invalidations') . " SET status = 1 WHERE idinvalidation = ?", [$idinvalidation]);
    }
}
