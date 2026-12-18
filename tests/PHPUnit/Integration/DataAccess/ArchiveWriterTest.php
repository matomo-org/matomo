<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\DataAccess;

use Piwik\Access;
use Piwik\Archive\ArchiveInvalidator;
use Piwik\Archive\ArchivePurger;
use Piwik\ArchiveProcessor\Parameters;
use Piwik\ArchiveProcessor\Rules;
use Piwik\Common;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\DataAccess\ArchiveSelector;
use Piwik\DataAccess\ArchiveTableCreator;
use Piwik\DataAccess\ArchiveWriter;
use Piwik\DataAccess\Model;
use Piwik\Date;
use Piwik\Db;
use Piwik\Period\Day;
use Piwik\Period\Factory as PeriodFactory;
use Piwik\Plugins\CoreAdminHome\Tasks;
use Piwik\Plugins\CoreAdminHome\Tasks\ArchivesToPurgeDistributedList;
use Piwik\Segment;
use Piwik\Sequence;
use Piwik\Site;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

class TestArchiveWriter extends ArchiveWriter
{
    public function flushSpools()
    {
        parent::flushSpools();
    }
}

/**
 * @group ArchiveWriterTest
 * @group Archive
 * @group Core
 */
class ArchiveWriterTest extends IntegrationTestCase
{
    private $idSite;

    public function setUp(): void
    {
        parent::setUp();

        Access::getInstance()->setSuperUserAccess(true);
        $this->idSite = Fixture::createWebsite('2019-08-29');
    }

    public function testBrowserArchivingKeepsSelectedSegmentArchiveReadableUntilPurge(): void
    {
        Rules::setBrowserTriggerArchiving(true);
        $date = '2019-08-29';
        Date::$now = strtotime("$date 12:00:00");
        $segment = 'visitorType==returning';
        $writer = $this->buildWriter('day', $date, false, $segment);
        $selectedId = $writer->initNewArchive();
        $writer->insertRecord('nb_visits', 3);
        $writer->finalizeArchive();

        // Select just before the 15-minute freshness cutoff, then replace the archive during the read.
        Date::$now += 895;
        $params = new Parameters(new Site($this->idSite), new Day(Date::factory($date)), new Segment($segment, []));
        $selection = ArchiveSelector::getArchiveIdAndVisits($params, Date::$now - 900);
        $this->assertEquals([$selectedId], $selection['idArchives']);

        $read = static function ($id) use ($date): array {
            $rows = ArchiveSelector::getArchiveData(["$date,$date" => [$id]], ['nb_visits'], 'numeric', null);
            return array_column($rows, 'value');
        };
        foreach ([4, 5] as $visits) {
            Date::$now += 10;
            StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([$this->idSite], [Date::factory($date)], false, null);
            $replacement = $this->buildWriter('day', $date, false, $segment);
            $newId = $replacement->initNewArchive();
            $replacement->insertRecord('nb_visits', $visits);
            $replacement->finalizeArchive();
            $this->assertEquals([3], $read($selectedId));
        }

        (new ArchivePurger())->purgeInvalidatedArchivesFrom(Date::factory($date));
        $this->assertSame([], $read($selectedId));
        $this->assertEquals([5], $read($newId));
    }

    /**
     * @dataProvider getBrowserArchivePeriods
     */
    public function testDailyPurgeKeepsOnlyLatestBrowserArchive(string $today, string $period, string $date): void
    {
        Rules::setBrowserTriggerArchiving(true);
        Date::$now = strtotime("$today 00:00:00");
        $start = PeriodFactory::makePeriodFromQueryParams('UTC', $period, $date)->getDateStart()->toString();
        $invalidations = new ArchivesToPurgeDistributedList();
        $months = $invalidations->getAll();
        foreach ([1, 2, 3] as $visits) {
            $writer = $this->buildWriter($period, $date);
            $writer->initNewArchive();
            $writer->insertRecord('nb_visits', $visits);
            $writer->finalizeArchive();
            Date::$now += 900;
        }

        $this->assertCount(3, array_unique(array_column($this->getAllColsOfAllNumericRows($start), 'idarchive')));
        // An invalidation started before these browser requests and now saves its own month.
        $months[] = '2025_10';
        $invalidations->setAll($months);
        StaticContainer::get(Tasks::class)->purgeInvalidatedArchives();
        $rows = $this->getAllColsOfAllNumericRows($start);
        $this->assertCount(1, array_unique(array_column($rows, 'idarchive')));
        $this->assertEquals(3, array_column($rows, 'value', 'name')['nb_visits']);
    }

    public static function getBrowserArchivePeriods(): array
    {
        return [
            'today' => ['2026-09-04', 'day', '2026-09-04'],
            'current month' => ['2026-09-04', 'month', '2026-09-04'],
            'current year' => ['2026-09-04', 'year', '2026-09-04'],
            'week on first of month' => ['2026-09-01', 'week', '2026-09-01'],
            'week starting last month' => ['2026-09-04', 'week', '2026-09-04'],
            'previous year' => ['2027-01-01', 'year', '2026-12-31'],
        ];
    }

    public function testBrowserArchivingRemovesArchivesReplacedMoreThanAnHourAgo(): void
    {
        Rules::setBrowserTriggerArchiving(true);
        Date::$now = strtotime('2020-04-05 03:00:00');
        $date = '2019-08-29';

        $row = ['idsite' => $this->idSite, 'date1' => $date, 'date2' => $date, 'period' => 1, 'name' => 'done'];
        $this->insertArchiveData([
            ['idarchive' => 1, 'value' => ArchiveWriter::DONE_INVALIDATED, 'ts_archived' => '2020-04-05 01:30:00'] + $row,
            ['idarchive' => 2, 'value' => ArchiveWriter::DONE_INVALIDATED, 'ts_archived' => '2020-04-05 01:45:00'] + $row,
            // Does not replace archive 2, which may be read together with it.
            ['idarchive' => 3, 'value' => ArchiveWriter::DONE_PARTIAL, 'ts_archived' => '2020-04-05 01:50:00'] + $row,
            // Replaced archive 2 only 30 minutes ago.
            ['idarchive' => 4, 'value' => ArchiveWriter::DONE_INVALIDATED, 'ts_archived' => '2020-04-05 02:30:00'] + $row,
        ]);

        $writer = $this->buildWriter('day', $date);
        $writer->initNewArchive();
        $writer->finalizeArchive();

        $this->assertEquals([2, 3, 4, 5], array_column($this->getAllColsOfAllNumericRows($date), 'idarchive'));
    }

    /**
     * @dataProvider getImmediateCleanupCases
     */
    public function testFinalizeArchiveRemovesOldArchivesImmediatelyIfNotPartial(bool $isBrowserArchivingEnabled, ?string $trigger): void
    {
        Rules::setBrowserTriggerArchiving($isBrowserArchivingEnabled);
        Date::$now = strtotime('2020-04-05 03:00:00');

        $period = 'day';
        $date = '2019-08-29';

        $initialArchiveData = [
            ['idarchive' => 1, 'idsite' => $this->idSite, 'date1' => '2019-08-29', 'date2' => '2019-08-29', 'period' => 1, 'name' => 'done', 'value' => ArchiveWriter::DONE_PARTIAL, 'ts_archived' => '2020-02-02 03:44:44'],
            ['idarchive' => 2, 'idsite' => $this->idSite, 'date1' => '2019-08-29', 'date2' => '2019-08-29', 'period' => 1, 'name' => 'done', 'value' => ArchiveWriter::DONE_OK, 'ts_archived' => '2020-02-04 03:44:44'],
        ];

        $this->insertArchiveData($initialArchiveData);

        $writer = $this->buildWriter($period, $date);
        $writer->initNewArchive();
        $writer->insertRecord('nb_visits', 5);

        $this->assertEquals($initialArchiveData, $this->getAllColsOfAllNumericRows($date));

        $_GET['trigger'] = $trigger;
        try {
            $writer->finalizeArchive();
        } finally {
            unset($_GET['trigger']);
        }

        $expected = [
            ['idarchive' => 3, 'idsite' => 1, 'date1' => '2019-08-29', 'date2' => '2019-08-29', 'period' => 1, 'name' => 'done', 'value' => 1, 'ts_archived' => '2020-04-05 03:00:00'],
            ['idarchive' => 3, 'idsite' => 1, 'date1' => '2019-08-29', 'date2' => '2019-08-29', 'period' => 1, 'name' => 'nb_visits', 'value' => 5, 'ts_archived' => '2020-04-05 03:00:00'],
        ];
        $this->assertEquals($expected, $this->getAllColsOfAllNumericRows($date));
    }

    public static function getImmediateCleanupCases(): array
    {
        return [
            'archive.php' => [true, 'archivephp'],
            'browser archiving disabled' => [false, null],
        ];
    }

    public function testFinalizeArchiveDoesNotRemoveOldArchivesIfPartial()
    {
        Date::$now = strtotime('2020-04-05 03:00:00');

        $period = 'day';
        $date = '2019-08-29';

        $initialArchiveData = [
            ['idarchive' => 1, 'idsite' => $this->idSite, 'date1' => '2019-08-29', 'date2' => '2019-08-29', 'period' => 1, 'name' => 'done', 'value' => ArchiveWriter::DONE_OK, 'ts_archived' => '2020-02-02 03:44:44'],
            ['idarchive' => 2, 'idsite' => $this->idSite, 'date1' => '2019-08-29', 'date2' => '2019-08-29', 'period' => 1, 'name' => 'done', 'value' => ArchiveWriter::DONE_PARTIAL, 'ts_archived' => '2020-02-04 03:44:44'],
        ];

        $this->insertArchiveData($initialArchiveData);

        $writer = $this->buildWriter($period, $date, $isPartial = true);
        $writer->initNewArchive();
        $writer->insertRecord('nb_visits', 5);

        $this->assertEquals($initialArchiveData, $this->getAllColsOfAllNumericRows($date));

        $writer->finalizeArchive();

        $expected = [
            ['idarchive' => 1, 'idsite' => $this->idSite, 'date1' => '2019-08-29', 'date2' => '2019-08-29', 'period' => 1, 'name' => 'done', 'value' => ArchiveWriter::DONE_OK, 'ts_archived' => '2020-02-02 03:44:44'],
            ['idarchive' => 2, 'idsite' => $this->idSite, 'date1' => '2019-08-29', 'date2' => '2019-08-29', 'period' => 1, 'name' => 'done', 'value' => ArchiveWriter::DONE_PARTIAL, 'ts_archived' => '2020-02-04 03:44:44'],
            ['idarchive' => 3, 'idsite' => 1, 'date1' => '2019-08-29', 'date2' => '2019-08-29', 'period' => 1, 'name' => 'done', 'value' => 5, 'ts_archived' => '2020-04-05 03:00:00'],
            ['idarchive' => 3, 'idsite' => 1, 'date1' => '2019-08-29', 'date2' => '2019-08-29', 'period' => 1, 'name' => 'nb_visits', 'value' => 5, 'ts_archived' => '2020-04-05 03:00:00'],
        ];
        $this->assertEquals($expected, $this->getAllColsOfAllNumericRows($date));
    }

    /**
     * @dataProvider getTestDataForFinalizeArchiveInvalidatedDuringArchiving
     */
    public function testFinalizeArchiveInvalidatedDuringArchiving(bool $isPartial, int $expectedValue)
    {
        $date = '2019-08-29';

        $writer = $this->buildWriter('day', $date, $isPartial);
        $writer->initNewArchive();
        $writer->insertRecord('nb_visits', 5);
        $writer->flushSpools();

        $numericTable = ArchiveTableCreator::getNumericTable(Date::factory($date), true);
        (new Model())->updateArchiveStatus($numericTable, $writer->getIdArchive(), 'done', ArchiveWriter::DONE_ERROR_INVALIDATED);

        $writer->finalizeArchive();

        $this->assertNumericArchiveExists(Day::PERIOD_ID, $date, 'done', $expectedValue);
    }

    public function getTestDataForFinalizeArchiveInvalidatedDuringArchiving(): iterable
    {
        yield 'full archive is finalized as invalidated' => [false, ArchiveWriter::DONE_INVALIDATED];
        yield 'partial archive stays partial' => [true, ArchiveWriter::DONE_PARTIAL];
    }

    public function testFinaliseArchiveWritesArchiveStatusToFile()
    {
        $period = 'day';
        $date = '2019-08-29';

        $writer = $this->buildWriter($period, $date);
        $writer->initNewArchive();
        $writer->finalizeArchive();

        $this->assertNumericArchiveExists(Day::PERIOD_ID, $date, 'done', ArchiveWriter::DONE_OK);
    }

    public function testInitNewArchiveDoesNotWriteNewArchiveStatusToFileRightAway()
    {
        $period = 'day';
        $date = '2019-08-29';

        $writer = $this->buildWriter($period, $date);
        $writer->initNewArchive();

        $this->assertEquals(array(), $this->getAllNumericRows($date));

        // now we flush and it should be written
        $writer->flushSpools();
        $this->assertCount(1, $this->getAllNumericRows($date));
        $this->assertNumericArchiveExists(Day::PERIOD_ID, $date, 'done', ArchiveWriter::DONE_ERROR);
    }

    public function testInsertRecordNotFlushedUntilFinaliseCalled()
    {
        $period = 'day';
        $date = '2019-08-29';
        $fieldName = 'MyPlugin.myDataField';

        $writer = $this->buildWriter($period, $date);
        $writer->initNewArchive();
        $writer->insertRecord($fieldName, 29);

        $this->assertNumericArchiveNotExists(Day::PERIOD_ID, $date, $fieldName);

        $writer->finalizeArchive();
        $this->assertNumericArchiveExists(Day::PERIOD_ID, $date, $fieldName, 29);
    }

    public function testInsertRecordNumericAndBlobRecords()
    {
        $period = 'day';
        $date = '2019-08-29';
        $numericFieldName = 'MyPlugin.myDataField';
        $blobFieldName = 'MyPlugin.myDataTable';

        $writer = $this->buildWriter($period, $date);
        $writer->initNewArchive();
        $writer->insertRecord($numericFieldName, 42);
        $writer->insertRecord($blobFieldName, 'here is a blob');

        $writer->finalizeArchive();
        $this->assertNumericArchiveExists(Day::PERIOD_ID, $date, $numericFieldName, 42);
        $this->assertBlobArchiveNotExists(Day::PERIOD_ID, $date, $numericFieldName);
        $this->assertBlobArchiveExists(Day::PERIOD_ID, $date, $blobFieldName, 'here is a blob');
        $this->assertNumericArchiveNotExists(Day::PERIOD_ID, $date, $blobFieldName);
    }

    public function testInsertRecordMultipleCallsBeforeFlushing()
    {
        $period = 'day';
        $date = '2019-08-29';
        $fields = array(
            'MyPlugin.field1' => 3,
            'MyPlugin.field2' => '3983',
            'MyPlugin.field3' => 0.235,
        );

        $writer = $this->buildWriter($period, $date);
        $writer->initNewArchive();
        foreach ($fields as $name => $value) {
            $writer->insertRecord($name, $value);
        }

        foreach ($fields as $name => $value) {
            $this->assertNumericArchiveNotExists(Day::PERIOD_ID, $date, $name);
        }

        $writer->finalizeArchive();

        foreach ($fields as $name => $value) {
            $this->assertNumericArchiveExists(Day::PERIOD_ID, $date, $name, $value);
        }
    }

    public function testInsertRecordFlushesAfterFiftyNumericRecords()
    {
        $period = 'day';
        $date = '2019-08-29';

        // 51 records => all should be written except last one. Skip 0 as empty values do not get added to spool
        $fields = array();
        for ($i = 1; $i <= 51; $i++) {
            $fields['MyPlugin.field' . $i] = $i;
        }

        $writer = $this->buildWriter($period, $date);
        $writer->initNewArchive();
        foreach ($fields as $name => $value) {
            $writer->insertRecord($name, $value);
            if ($value <= 48) {
                $this->assertNumericArchiveNotExists(Day::PERIOD_ID, $date, $name);
            }
        }

        foreach ($fields as $name => $value) {
            if ($value <= 49) {
                $this->assertNumericArchiveExists(Day::PERIOD_ID, $date, $name, $value);
            } else {
                $this->assertNumericArchiveNotExists(Day::PERIOD_ID, $date, $name);
            }
        }
    }

    public function testHigherCompressionLevelCreatesSmallerBlobs()
    {
        $period = 'day';
        $date1 = '2025-04-29';
        $date2 = '2025-04-30';
        $name = 'MyPlugin.myField';
        $content = bin2hex(random_bytes(1000000)); // long random string

        // set the lowest compression level
        Config::getInstance()->General['archive_blob_compression_level'] = 0;

        $writer = $this->buildWriter($period, $date1);
        $writer->initNewArchive();
        $writer->insertBlobRecord($name, $content);
        $writer->finalizeArchive();

        // set the highest compression level
        Config::getInstance()->General['archive_blob_compression_level'] = 9;

        $writer = $this->buildWriter($period, $date2);
        $writer->initNewArchive();
        $writer->insertBlobRecord($name, $content);
        $writer->finalizeArchive();

        // reset to the default compression level
        Config::getInstance()->General['archive_blob_compression_level'] = -1;

        $rowLowestCompression = $this->getRowFromArchive(Day::PERIOD_ID, $date1, $name, false);
        $rowHighestCompression = $this->getRowFromArchive(Day::PERIOD_ID, $date2, $name, false);

        $this->assertTrue(strlen($rowHighestCompression['value']) < strlen($rowLowestCompression['value']));
    }

    private function buildWriter($period, $date, $isPartial = false, $segment = '')
    {
        $oPeriod = PeriodFactory::makePeriodFromQueryParams('UTC', $period, $date);
        $segment = new Segment($segment, []);
        $params  = new Parameters(new Site($this->idSite), $oPeriod, $segment);
        if ($isPartial) {
            $params->setRequestedPlugin('ExamplePlugin');
            $params->setArchiveOnlyReport('report');
        }
        $writer  = new TestArchiveWriter($params);
        return $writer;
    }

    private function assertNumericArchiveExists($periodId, $date, $name, $expected): void
    {
        $row = $this->getRowFromArchive($periodId, $date, $name);
        $this->assertNotEmpty($row);
        $this->assertEquals($expected, $row['value']);
    }

    private function assertBlobArchiveExists($periodId, $date, $name, $expected): void
    {
        $row = $this->getRowFromArchive($periodId, $date, $name, false);
        $this->assertNotEmpty($row);
        $this->assertEquals($expected, $row['value']);
    }

    private function assertNumericArchiveNotExists($periodId, $date, $name): void
    {
        $row = $this->getRowFromArchive($periodId, $date, $name);
        $this->assertEmpty($row);
    }

    private function assertBlobArchiveNotExists($periodId, $date, $name): void
    {
        $row = $this->getRowFromArchive($periodId, $date, $name, false);
        $this->assertEmpty($row);
    }

    private function getAllNumericRows($date)
    {
        $archiveTableName = ArchiveTableCreator::getNumericTable(Date::factory($date), true);
        $sql = 'SELECT value FROM ' . $archiveTableName;

        return Db::fetchAll($sql);
    }
    private function getRowFromArchive($periodId, $date, $name, $numeric = true)
    {
        if ($numeric) {
            $archiveTableName = ArchiveTableCreator::getNumericTable(Date::factory($date), true);
        } else {
            $archiveTableName = ArchiveTableCreator::getBlobTable(Date::factory($date), true);
        }
        $sql = 'SELECT value FROM ' . $archiveTableName . ' WHERE name="' . $name
            . '" AND idsite=' . $this->idSite
            . ' AND date1="' . $date
            . '" AND date2="' . $date
            . '" AND period=' . $periodId;
        return Db::fetchRow($sql);
    }

    private function insertArchiveData($archiveRows): void
    {
        if (!empty($archiveRows)) {
            $idarchives = array_column($archiveRows, 'idarchive');
            $max = max($idarchives);

            $d = Date::factory($archiveRows[0]['date1']);
            $tableName = Common::prefixTable('archive_numeric_' . $d->toString('Y_m'));
            $seq = new Sequence($tableName);
            $seq->create($max);
        }

        foreach ($archiveRows as $row) {
            $d = Date::factory($row['date1']);
            $table = ArchiveTableCreator::getNumericTable($d, true);
            $tsArchived = isset($row['ts_archived']) ? $row['ts_archived'] : Date::now()->getDatetime();

            Db::query(
                "INSERT INTO `$table` (idarchive, idsite, period, date1, date2, `name`, `value`, ts_archived) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [$row['idarchive'], $row['idsite'], $row['period'], $row['date1'], $row['date2'], $row['name'], $row['value'], $tsArchived]
            );
        }
    }

    private function getAllColsOfAllNumericRows(string $date)
    {
        $archiveTableName = ArchiveTableCreator::getNumericTable(Date::factory($date), true);
        $sql = 'SELECT idarchive, idsite, date1, date2, period, name, value, ts_archived FROM ' . $archiveTableName;

        return Db::fetchAll($sql);
    }
}
