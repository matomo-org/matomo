<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\Archive;

use Piwik\Archive\ArchiveInvalidator;
use Piwik\ArchiveProcessor\Rules;
use Piwik\Cache;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\DataAccess\ArchiveWriter;
use Piwik\Date;
use Piwik\Db;
use Piwik\Metrics;
use Piwik\Period\Range;
use Piwik\Piwik;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Plugins\Goals\API as GoalsApi;

/**
 * @group PartialArchiveTest
 * @group Core
 */
class PartialArchiveTest extends IntegrationTestCase
{
    private static $dateTime = '2020-04-07 10:03:04';
    private $idGoal = 1;

    protected static function beforeTableDataCached()
    {
        parent::beforeTableDataCached();

        self::createWebsite();
        self::trackVisit();
    }

    public function testRangeArchivingOnlyArchivesSingleRecordWhenQueryingNumerics()
    {
        // first trigger all plugins archiving
        $_GET['trigger'] = 'archivephp';
        GoalsApi::getInstance()->get(1, 'day', '2020-04-07', false, $this->idGoal); // day first
        $data = GoalsApi::getInstance()->get(1, 'range', '2020-04-06,2020-04-09', false, $this->idGoal);
        $this->assertEquals([
            'nb_conversions' => 1,
            'nb_visits_converted' => 1,
            'revenue' => 0,
            'conversion_rate' => 'Intl_NumberFormatPercent',
            'nb_conversions_new_visit' => 1,
            'nb_visits_converted_new_visit' => 1,
            'revenue_new_visit' => 0,
            'conversion_rate_new_visit' => 'Intl_NumberFormatPercent',
            'nb_conversions_returning_visit' => 0,
            'nb_visits_converted_returning_visit' => 0,
            'revenue_returning_visit' => 0,
            'conversion_rate_returning_visit' => 'Intl_NumberFormatPercent',
        ], $data->getFirstRow()->getColumns());

        // check archive is all plugins archive as expected
        [$idArchives, $archiveInfo] = $this->getArchiveInfo('2020_04', Range::PERIOD_ID, false);
        $this->assertEquals([
            ['idsite' => 1, 'date1' => '2020-04-06', 'date2' => '2020-04-09', 'period' => Range::PERIOD_ID, 'name' => 'done', 'value' => ArchiveWriter::DONE_OK, 'blob_count' => 69],
        ], $archiveInfo);

        $maxIdArchive = $this->getMaxIdArchive('2020_04');

        self::trackAnotherVisit();

        // clear all caches used in archiving to avoid falsely skipping an archive
        // if the previous archiving detected it was skippable
        Cache::flushAll();

        // trigger browser archiving for range
        GoalsApi::getInstance()->get(1, 'day', '2020-04-08', false, $this->idGoal); // day first
        unset($_GET['trigger']);
        StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([1], ['2020-04-06,2020-04-09'], 'range');
        $data = GoalsApi::getInstance()->get(1, 'range', '2020-04-06,2020-04-09', false, $this->idGoal);
        $this->assertEquals([
            'nb_conversions' => 2,
            'nb_visits_converted' => 2,
            'revenue' => 0,
            'conversion_rate' => 'Intl_NumberFormatPercent',
            'nb_conversions_new_visit' => 2,
            'nb_visits_converted_new_visit' => 2,
            'revenue_new_visit' => 0,
            'conversion_rate_new_visit' => 'Intl_NumberFormatPercent',
            'nb_conversions_returning_visit' => 0,
            'nb_visits_converted_returning_visit' => 0,
            'revenue_returning_visit' => 0,
            'conversion_rate_returning_visit' => 'Intl_NumberFormatPercent',
        ], $data->getFirstRow()->getColumns());

        [$idArchives, $archiveInfo] = $this->getArchiveInfo('2020_04', Range::PERIOD_ID, false, $maxIdArchive);

        $archiveNames = $this->getArchiveNames('2020_04', $idArchives[0], 'numeric');
        $this->assertEquals([
            'Goal_1_nb_conversions',
            'Goal_1_nb_visits_converted',
            'Goal_1_revenue',
        ], $archiveNames);

        $blobArchiveNames = $this->getArchiveNames('2020_04', $idArchives[0]);
        $this->assertEquals([], $blobArchiveNames);

        $this->assertEquals([
            // expect only one blob for new range partial archive
            ['idsite' => 1, 'date1' => '2020-04-06', 'date2' => '2020-04-09', 'period' => Range::PERIOD_ID, 'name' => 'done.Goals', 'value' => ArchiveWriter::DONE_PARTIAL, 'blob_count' => 0],
            ['idsite' => 1, 'date1' => '2020-04-06', 'date2' => '2020-04-09', 'period' => Range::PERIOD_ID, 'name' => 'done.VisitsSummary', 'value' => ArchiveWriter::DONE_PARTIAL, 'blob_count' => 0],
        ], $archiveInfo);
    }

    public function testRangeArchivingOnlyArchivesSingleRecordWhenQueryingBlobs()
    {
        // first trigger all plugins archiving
        $_GET['trigger'] = 'archivephp';
        GoalsApi::getInstance()->getDaysToConversion(1, 'day', '2020-04-07', false, $this->idGoal); // day first
        $data = GoalsApi::getInstance()->getDaysToConversion(1, 'range', '2020-04-06,2020-04-09', false, $this->idGoal);
        $this->assertEquals(['label' => '0-0', Metrics::INDEX_NB_CONVERSIONS => 1], $data->getFirstRow()->getColumns());

        // check archive is all plugins archive as expected
        [$idArchives, $archiveInfo] = $this->getArchiveInfo('2020_04', Range::PERIOD_ID, false);
        $this->assertEquals([
            ['idsite' => 1, 'date1' => '2020-04-06', 'date2' => '2020-04-09', 'period' => Range::PERIOD_ID, 'name' => 'done', 'value' => ArchiveWriter::DONE_OK, 'blob_count' => 69],
        ], $archiveInfo);

        $maxIdArchive = $this->getMaxIdArchive('2020_04');

        self::trackAnotherVisit();

        // clear all caches used in archiving to avoid falsely skipping an archive
        // if the previous archiving detected it was skippable
        Cache::flushAll();

        // trigger browser archiving for range
        GoalsApi::getInstance()->getDaysToConversion(1, 'day', '2020-04-08', false, $this->idGoal); // first day
        unset($_GET['trigger']);
        StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([1], ['2020-04-06,2020-04-09'], 'range');
        $data = GoalsApi::getInstance()->getDaysToConversion(1, 'range', '2020-04-06,2020-04-09', false, $this->idGoal);
        $this->assertEquals(['label' => '0-0', Metrics::INDEX_NB_CONVERSIONS => 2], $data->getFirstRow()->getColumns());

        [$idArchives, $archiveInfo] = $this->getArchiveInfo('2020_04', Range::PERIOD_ID, false, $maxIdArchive);

        $archiveNames = $this->getArchiveNames('2020_04', $idArchives[0]);
        $this->assertEquals(['Goal_1_days_until_conv'], $archiveNames);

        $this->assertEquals([
            // expect only one blob for new range partial archive
            ['idsite' => 1, 'date1' => '2020-04-06', 'date2' => '2020-04-09', 'period' => Range::PERIOD_ID, 'name' => 'done.Goals', 'value' => ArchiveWriter::DONE_PARTIAL, 'blob_count' => 1],
        ], $archiveInfo);
    }

    public function testRangePartialArchivesStayUsableAfterADayOfTheRangeIsInvalidated()
    {
        $_GET['trigger'] = 'archivephp';
        GoalsApi::getInstance()->get(1, 'day', '2020-04-07', false, $this->idGoal);
        unset($_GET['trigger']);

        Rules::setBrowserTriggerArchiving(false);

        // each request archives only the report it asks for, in its own partial archive
        GoalsApi::getInstance()->getDaysToConversion(1, 'range', '2020-04-06,2020-04-09', false, $this->idGoal);
        GoalsApi::getInstance()->getVisitsUntilConversion(1, 'range', '2020-04-06,2020-04-09', false, $this->idGoal);

        StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([1], ['2020-04-07'], 'day');
        Cache::flushAll();

        [, $archiveInfo] = $this->getArchiveInfo('2020_04', Range::PERIOD_ID);
        $goalsArchiveValues = array_column(array_filter($archiveInfo, function ($row) {
            return $row['name'] === 'done.Goals';
        }), 'value');
        $this->assertEquals([ArchiveWriter::DONE_PARTIAL, ArchiveWriter::DONE_PARTIAL], $goalsArchiveValues);

        $maxIdArchive = $this->getMaxIdArchive('2020_04');

        $data = GoalsApi::getInstance()->getDaysToConversion(1, 'range', '2020-04-06,2020-04-09', false, $this->idGoal);
        $this->assertEquals(['label' => '0-0', Metrics::INDEX_NB_CONVERSIONS => 1], $data->getFirstRow()->getColumns());

        // an invalidated archive of a past range is archived again on request, which would also return the data
        $this->assertEquals($maxIdArchive, $this->getMaxIdArchive('2020_04'));
    }

    /**
     * @dataProvider getEventsThatForceArchiving
     */
    public function testStaleRangeReportIsArchivedAgainWhenANewerPartialHoldsOtherReports(?string $forcingEvent)
    {
        $listenerCalls = 0;
        if ($forcingEvent !== null) {
            Piwik::addAction($forcingEvent, function (&$idSites) use (&$listenerCalls) {
                $idSites[] = 1;
                $listenerCalls++;
            });
        }

        $_GET['trigger'] = 'archivephp';
        GoalsApi::getInstance()->get(1, 'day', '2020-04-07', false, $this->idGoal);
        unset($_GET['trigger']);

        Rules::setBrowserTriggerArchiving(false);

        $data = GoalsApi::getInstance()->getDaysToConversion(1, 'range', '2020-04-06,2020-04-09', false, $this->idGoal);
        $this->assertEquals(['label' => '0-0', Metrics::INDEX_NB_CONVERSIONS => 1], $data->getFirstRow()->getColumns());

        // the report's range archive is now older than the range time to live
        $staleTsArchived = Date::now()->subDay(1)->getDatetime();
        foreach (['archive_numeric_2020_04', 'archive_blob_2020_04'] as $table) {
            Db::query('UPDATE ' . Common::prefixTable($table) . ' SET ts_archived = ? WHERE period = ?', [$staleTsArchived, Range::PERIOD_ID]);
        }

        self::trackAnotherVisit();
        $_GET['trigger'] = 'archivephp';
        GoalsApi::getInstance()->get(1, 'day', '2020-04-08', false, $this->idGoal);
        unset($_GET['trigger']);
        Cache::flushAll();

        // a newer partial archive of the same range that holds a different report
        GoalsApi::getInstance()->getVisitsUntilConversion(1, 'range', '2020-04-06,2020-04-09', false, $this->idGoal);
        $maxIdArchive = $this->getMaxIdArchive('2020_04');

        $listenerCalls = 0;
        Cache::flushAll();
        $data = GoalsApi::getInstance()->getDaysToConversion(1, 'range', '2020-04-06,2020-04-09', false, $this->idGoal);
        $this->assertEquals(['label' => '0-0', Metrics::INDEX_NB_CONVERSIONS => 2], $data->getFirstRow()->getColumns());
        $this->assertSame($forcingEvent === null ? 0 : 1, $listenerCalls);

        [$idArchives] = $this->getArchiveInfo('2020_04', Range::PERIOD_ID, false, $maxIdArchive);
        $this->assertCount(1, $idArchives);
        $this->assertEquals(['Goal_1_days_until_conv'], $this->getArchiveNames('2020_04', $idArchives[0]));

        // the archived report is fresh now, so it is reused
        $maxIdArchive = $this->getMaxIdArchive('2020_04');
        $data = GoalsApi::getInstance()->getDaysToConversion(1, 'range', '2020-04-06,2020-04-09', false, $this->idGoal);
        $this->assertEquals(['label' => '0-0', Metrics::INDEX_NB_CONVERSIONS => 2], $data->getFirstRow()->getColumns());
        $this->assertEquals($maxIdArchive, $this->getMaxIdArchive('2020_04'));
    }

    public function getEventsThatForceArchiving(): iterable
    {
        yield 'no listener' => [null];
        yield 'site archived even without visits' => ['Archiving.getIdSitesToArchiveWhenNoVisits'];
        yield 'site not using the tracker' => ['CronArchive.getIdSitesNotUsingTracker'];
    }

    private static function createWebsite()
    {
        Fixture::createWebsite('2018-05-05 09:00:00');
        GoalsApi::getInstance()->addGoal(1, 'test goal', 'url', 'http', 'contains');
    }

    private static function trackVisit()
    {
        $t = Fixture::getTracker(1, self::$dateTime);
        $t->setUrl('http://site.com/path');
        Fixture::checkResponse($t->doTrackPageView('page title'));
    }

    private static function trackAnotherVisit()
    {
        $t = Fixture::getTracker(1, Date::factory(self::$dateTime)->addDay(1)->getDatetime());
        $t->setUrl('http://site.com/path2');
        Fixture::checkResponse($t->doTrackPageView('page title 2'));
    }

    private function getArchiveInfo($yearMonth, $period, $segmentHash = false, $idArchiveGreaterThan = 0)
    {
        $sql = 'SELECT idarchive, idsite, date1, date2, period, name, value FROM '
            . Common::prefixTable('archive_numeric_' . $yearMonth)
            . ' WHERE (name = \'done' . $segmentHash . '\' OR name LIKE \'done' . $segmentHash . '.%\') AND period = ? AND idarchive > ?';
        $archiveNumericInfo = Db::fetchAll($sql, [$period, $idArchiveGreaterThan]);

        $sql = 'SELECT idarchive, COUNT(DISTINCT name) AS blob_count FROM ' . Common::prefixTable('archive_blob_' . $yearMonth)
            . ' GROUP BY idarchive';
        $archiveBlobInfo = Db::fetchAll($sql);
        $archiveBlobInfo = array_column($archiveBlobInfo, 'blob_count', 'idarchive');

        $idArchives = [];
        foreach ($archiveNumericInfo as &$row) {
            // Cast integer columns so assertions don't drift between PHP/PDO configurations
            // that stringify integer fetches.
            $row['idsite'] = (int) $row['idsite'];
            $row['period'] = (int) $row['period'];
            $row['value']  = (int) $row['value'];
            $row['blob_count'] = (int) ($archiveBlobInfo[$row['idarchive']] ?? 0);

            // archives can randomly be created out of order despite not using core:archive, so we don't check their
            // value. we still need to use it, though, so we return the values.
            $idArchives[] = $row['idarchive'];
            unset($row['idarchive']);
        }

        return [$idArchives, $archiveNumericInfo];
    }

    private function getArchiveNames($yearMonth, $idArchive, $type = 'blob')
    {
        $sql = 'SELECT DISTINCT name FROM ' . Common::prefixTable('archive_' . $type . '_' . $yearMonth)
            . ' WHERE idarchive = ? AND name NOT LIKE \'done%\'';
        $rows = Db::fetchAll($sql, [$idArchive]);
        $rows = array_column($rows, 'name');
        return $rows;
    }

    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);
        $fixture->createSuperUser = true;
    }

    private function getMaxIdArchive($yearMonth)
    {
        return Db::fetchOne('SELECT MAX(idarchive) FROM ' . Common::prefixTable('archive_numeric_' . $yearMonth));
    }
}
