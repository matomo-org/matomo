<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\API\tests\Integration\Filter\DataComparisonFilter;

use Piwik\DataTable;
use Piwik\Period\Factory;
use Piwik\Plugins\API\Filter\DataComparisonFilter\ComparisonRowGenerator;
use Piwik\Plugins\SegmentEditor\API;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

class ComparisonRowGeneratorTest extends IntegrationTestCase
{
    public const TEST_SEGMENT = 'browserCode==ff';
    public const OTHER_SEGMENT = 'operatingSystemCode=WIN';

    protected static function beforeTableDataCached()
    {
        parent::beforeTableDataCached();

        API::getInstance()->add('test segment', self::TEST_SEGMENT);
    }

    public function testCompareTablesShouldCompareTwoDataTablesCorrectly()
    {
        $table1 = $this->makeTable([
            ['label' => 'row1', 'nb_visits' => 5, 'nb_actions' => 10],
            ['label' => 'row2', 'nb_visits' => 10, 'nb_actions' => 25],
            ['label' => 'row3', 'nb_visits' => 20],
            ['label' => 'row4', 'nb_actions' => 30],
        ]);

        $table2 = $this->makeTable([
            ['label' => 'row1', 'nb_visits' => 10, 'nb_actions' => 5],
            ['label' => 'row3', 'somethingelse' => 25],
        ]);

        $compareMetadata = [
            'compareSegment' => self::TEST_SEGMENT,
            'comparePeriod' => 'day',
            'compareDate' => '2012-03-04',
        ];

        $comparisonRowGenerator = new ComparisonRowGenerator('reportSegment', false, []);
        $comparisonRowGenerator->compareTables($compareMetadata, $table1, $table2);

        $xmlContent = $this->toXml($table1);

        $expectedXml = <<<END
<?xml version="1.0" encoding="utf-8" ?>
<result>
	<row>
		<label>row1</label>
		<nb_visits>5</nb_visits>
		<nb_actions>10</nb_actions>
		<comparisons>
			<row>
				<nb_visits>10</nb_visits>
				<nb_actions>5</nb_actions>
				<compareSegment>browserCode==ff</compareSegment>
				<comparePeriod>day</comparePeriod>
				<compareDate>2012-03-04</compareDate>
				<idsubdatatable>-1</idsubdatatable>
			</row>
		</comparisons>
	</row>
	<row>
		<label>row2</label>
		<nb_visits>10</nb_visits>
		<nb_actions>25</nb_actions>
		<comparisons>
			<row>
				<nb_visits>0</nb_visits>
				<nb_actions>0</nb_actions>
				<compareSegment>browserCode==ff</compareSegment>
				<comparePeriod>day</comparePeriod>
				<compareDate>2012-03-04</compareDate>
				<idsubdatatable>-1</idsubdatatable>
			</row>
		</comparisons>
	</row>
	<row>
		<label>row3</label>
		<nb_visits>20</nb_visits>
		<comparisons>
			<row>
				<somethingelse>25</somethingelse>
				<compareSegment>browserCode==ff</compareSegment>
				<comparePeriod>day</comparePeriod>
				<compareDate>2012-03-04</compareDate>
				<idsubdatatable>-1</idsubdatatable>
			</row>
		</comparisons>
	</row>
	<row>
		<label>row4</label>
		<nb_actions>30</nb_actions>
		<comparisons>
			<row>
				<nb_actions>0</nb_actions>
				<compareSegment>browserCode==ff</compareSegment>
				<comparePeriod>day</comparePeriod>
				<compareDate>2012-03-04</compareDate>
				<idsubdatatable>-1</idsubdatatable>
			</row>
		</comparisons>
	</row>
</result>
END;
        $this->assertEquals($expectedXml, $xmlContent);
    }

    public function testCompareTablesShouldUseFirstTableRowsForComparisons()
    {
        $table1 = $this->makeTable([
            ['label' => 'row1', 'nb_visits' => 10, 'nb_actions' => 5],
            ['label' => 'row3', 'somethingelse' => 25],
        ]);

        $table2 = $this->makeTable([
            ['label' => 'row1', 'nb_visits' => 5, 'nb_actions' => 10],
            ['label' => 'row2', 'nb_visits' => 10, 'nb_actions' => 25],
            ['label' => 'row3', 'nb_visits' => 20],
            ['label' => 'row4', 'nb_actions' => 30],
        ]);

        $compareMetadata = [
            'compareSegment' => self::TEST_SEGMENT,
            'comparePeriod' => 'day',
            'compareDate' => '2012-03-04',
        ];

        $comparisonRowGenerator = new ComparisonRowGenerator('reportSegment', false, []);
        $comparisonRowGenerator->compareTables($compareMetadata, $table1, $table2);

        $xmlContent = $this->toXml($table1);

        $expectedXml = <<<END
<?xml version="1.0" encoding="utf-8" ?>
<result>
	<row>
		<label>row1</label>
		<nb_visits>10</nb_visits>
		<nb_actions>5</nb_actions>
		<comparisons>
			<row>
				<nb_visits>5</nb_visits>
				<nb_actions>10</nb_actions>
				<compareSegment>browserCode==ff</compareSegment>
				<comparePeriod>day</comparePeriod>
				<compareDate>2012-03-04</compareDate>
				<idsubdatatable>-1</idsubdatatable>
			</row>
		</comparisons>
	</row>
	<row>
		<label>row3</label>
		<somethingelse>25</somethingelse>
		<comparisons>
			<row>
				<nb_visits>20</nb_visits>
				<compareSegment>browserCode==ff</compareSegment>
				<comparePeriod>day</comparePeriod>
				<compareDate>2012-03-04</compareDate>
				<idsubdatatable>-1</idsubdatatable>
			</row>
		</comparisons>
	</row>
</result>
END;
        $this->assertEquals($expectedXml, $xmlContent);
    }

    public function testCompareTablesShouldCompareTwoDataTableMapsCorrectly()
    {
        $tableSet1 = $this->makeTableMap([
            '2012-01-01' => [
                ['label' => 'row1', 'nb_visits' => 10, 'nb_actions' => 15],
                ['label' => 'row2', 'nb_visits' => 15, 'nb_actions' => 15],
                ['label' => 'row3', 'nb_visits' => 20, 'nb_actions' => 10],
            ],
            '2012-02-01' => [
                ['label' => 'row2', 'nb_visits' => 25, 'nb_actions' => 25],
            ],
            '2012-03-01' => [
                ['label' => 'row3', 'nb_visits' => 20, 'nb_actions' => 10],
                ['label' => 'row4', 'nb_visits' => 40, 'nb_actions' => 50],
            ],
        ]);

        $tableSet2 = $this->makeTableMap([
            '2012-01-01' => [
                ['label' => 'row1', 'nb_visits' => 10, 'nb_actions' => 15],
            ],
            '2012-02-01' => [
                ['label' => 'row2', 'nb_visits' => 15, 'nb_actions' => 15],
                ['label' => 'row3', 'nb_visits' => 20, 'nb_actions' => 10],
            ],
            '2012-03-01' => [
                ['label' => 'row2', 'nb_visits' => 25, 'nb_actions' => 25],
                ['label' => 'row3', 'nb_visits' => 20, 'nb_actions' => 10],
                ['label' => 'row4', 'nb_visits' => 40, 'nb_actions' => 50],
            ],
        ]);

        $compareMetadata = [
            'compareSegment' => self::OTHER_SEGMENT,
            'comparePeriod' => 'month',
            'compareDate' => '2012-01-01,2012-03-01',
        ];

        $comparisonRowGenerator = new ComparisonRowGenerator('reportSegment', false, []);
        $comparisonRowGenerator->compareTables($compareMetadata, $tableSet1, $tableSet2);

        $xmlContent = $this->toXml($tableSet1);

        $expectedXml = <<<END
<?xml version="1.0" encoding="utf-8" ?>
<results>
	<result date="2012-01">
		<row>
			<label>row1</label>
			<nb_visits>10</nb_visits>
			<nb_actions>15</nb_actions>
			<comparisons>
				<row>
					<nb_visits>10</nb_visits>
					<nb_actions>15</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
		<row>
			<label>row2</label>
			<nb_visits>15</nb_visits>
			<nb_actions>15</nb_actions>
			<comparisons>
				<row>
					<nb_visits>0</nb_visits>
					<nb_actions>0</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
		<row>
			<label>row3</label>
			<nb_visits>20</nb_visits>
			<nb_actions>10</nb_actions>
			<comparisons>
				<row>
					<nb_visits>0</nb_visits>
					<nb_actions>0</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
	</result>
	<result date="2012-02">
		<row>
			<label>row2</label>
			<nb_visits>25</nb_visits>
			<nb_actions>25</nb_actions>
			<comparisons>
				<row>
					<nb_visits>15</nb_visits>
					<nb_actions>15</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
	</result>
	<result date="2012-03">
		<row>
			<label>row3</label>
			<nb_visits>20</nb_visits>
			<nb_actions>10</nb_actions>
			<comparisons>
				<row>
					<nb_visits>20</nb_visits>
					<nb_actions>10</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
		<row>
			<label>row4</label>
			<nb_visits>40</nb_visits>
			<nb_actions>50</nb_actions>
			<comparisons>
				<row>
					<nb_visits>40</nb_visits>
					<nb_actions>50</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
	</result>
</results>
END;
        $this->assertEquals($expectedXml, $xmlContent);
    }

    public function testCompareTablesShouldCompareTwoDataTaleMapsOfDifferentLengthsCorrectlyWhenFirstIsLonger()
    {
        $tableSet1 = $this->makeTableMap([
            '2012-01-01' => [
                ['label' => 'row1', 'nb_visits' => 10, 'nb_actions' => 15],
                ['label' => 'row2', 'nb_visits' => 15, 'nb_actions' => 15],
                ['label' => 'row3', 'nb_visits' => 20, 'nb_actions' => 10],
            ],
            '2012-02-01' => [
                ['label' => 'row2', 'nb_visits' => 25, 'nb_actions' => 25],
            ],
            '2012-03-01' => [
                ['label' => 'row3', 'nb_visits' => 20, 'nb_actions' => 10],
                ['label' => 'row4', 'nb_visits' => 40, 'nb_actions' => 50],
            ],
        ]);

        $tableSet2 = $this->makeTableMap([
            '2012-01-01' => [
                ['label' => 'row1', 'nb_visits' => 10, 'nb_actions' => 15],
            ],
            '2012-02-01' => [
                // empty
            ],
        ]);

        $compareMetadata = [
            'compareSegment' => self::OTHER_SEGMENT,
            'comparePeriod' => 'month',
            'compareDate' => '2012-01-01,2012-03-01',
        ];

        $comparisonRowGenerator = new ComparisonRowGenerator('reportSegment', false, []);
        $comparisonRowGenerator->compareTables($compareMetadata, $tableSet1, $tableSet2);

        $xmlContent = $this->toXml($tableSet1);

        $expectedXml = <<<END
<?xml version="1.0" encoding="utf-8" ?>
<results>
	<result date="2012-01">
		<row>
			<label>row1</label>
			<nb_visits>10</nb_visits>
			<nb_actions>15</nb_actions>
			<comparisons>
				<row>
					<nb_visits>10</nb_visits>
					<nb_actions>15</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
		<row>
			<label>row2</label>
			<nb_visits>15</nb_visits>
			<nb_actions>15</nb_actions>
			<comparisons>
				<row>
					<nb_visits>0</nb_visits>
					<nb_actions>0</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
		<row>
			<label>row3</label>
			<nb_visits>20</nb_visits>
			<nb_actions>10</nb_actions>
			<comparisons>
				<row>
					<nb_visits>0</nb_visits>
					<nb_actions>0</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
	</result>
	<result date="2012-02">
		<row>
			<label>row2</label>
			<nb_visits>25</nb_visits>
			<nb_actions>25</nb_actions>
			<comparisons>
				<row>
					<nb_visits>0</nb_visits>
					<nb_actions>0</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
	</result>
	<result date="2012-03">
		<row>
			<label>row3</label>
			<nb_visits>20</nb_visits>
			<nb_actions>10</nb_actions>
			<comparisons>
				<row>
					<nb_visits>0</nb_visits>
					<nb_actions>0</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
		<row>
			<label>row4</label>
			<nb_visits>40</nb_visits>
			<nb_actions>50</nb_actions>
			<comparisons>
				<row>
					<nb_visits>0</nb_visits>
					<nb_actions>0</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
	</result>
</results>
END;
        $this->assertEquals($expectedXml, $xmlContent);
    }

    public function testCompareTablesShouldCompareTwoDataTaleMapsOfDifferentLengthsCorrectlyWhenFirstIsShorter()
    {
        $tableSet1 = $this->makeTableMap([
            '2012-01-01' => [
                ['label' => 'row1', 'nb_visits' => 10, 'nb_actions' => 15],
                ['label' => 'row2', 'nb_visits' => 15, 'nb_actions' => 15],
                ['label' => 'row3', 'nb_visits' => 20, 'nb_actions' => 10],
            ],
            '2012-02-01' => [
                // empty
            ],
        ]);

        $tableSet2 = $this->makeTableMap([
            '2012-01-01' => [
                ['label' => 'row1', 'nb_visits' => 10, 'nb_actions' => 15],
            ],
            '2012-02-01' => [
                ['label' => 'row2', 'nb_visits' => 15, 'nb_actions' => 15],
                ['label' => 'row3', 'nb_visits' => 20, 'nb_actions' => 10],
            ],
            '2012-03-01' => [
                ['label' => 'row2', 'nb_visits' => 25, 'nb_actions' => 25],
                ['label' => 'row3', 'nb_visits' => 20, 'nb_actions' => 10],
                ['label' => 'row4', 'nb_visits' => 40, 'nb_actions' => 50],
            ],
        ]);

        $compareMetadata = [
            'compareSegment' => self::OTHER_SEGMENT,
            'comparePeriod' => 'month',
            'compareDate' => '2012-01-01,2012-03-01',
        ];

        $comparisonRowGenerator = new ComparisonRowGenerator('reportSegment', false, []);
        $comparisonRowGenerator->compareTables($compareMetadata, $tableSet1, $tableSet2);

        $xmlContent = $this->toXml($tableSet1);

        $expectedXml = <<<END
<?xml version="1.0" encoding="utf-8" ?>
<results>
	<result date="2012-01">
		<row>
			<label>row1</label>
			<nb_visits>10</nb_visits>
			<nb_actions>15</nb_actions>
			<comparisons>
				<row>
					<nb_visits>10</nb_visits>
					<nb_actions>15</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
		<row>
			<label>row2</label>
			<nb_visits>15</nb_visits>
			<nb_actions>15</nb_actions>
			<comparisons>
				<row>
					<nb_visits>0</nb_visits>
					<nb_actions>0</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
		<row>
			<label>row3</label>
			<nb_visits>20</nb_visits>
			<nb_actions>10</nb_actions>
			<comparisons>
				<row>
					<nb_visits>0</nb_visits>
					<nb_actions>0</nb_actions>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
	</result>
	<result date="2012-02">
		<row>
			<comparisons>
				<row>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
	</result>
	<result date="2012-03">
		<row>
			<comparisons>
				<row>
					<compareSegment>operatingSystemCode=WIN</compareSegment>
					<comparePeriod>month</comparePeriod>
					<compareDate>2012-01-01,2012-03-01</compareDate>
					<idsubdatatable>-1</idsubdatatable>
				</row>
			</comparisons>
		</row>
	</result>
</results>
END;
        $this->assertEquals($expectedXml, $xmlContent);
    }

    public function testCompareTablesShouldMatchByCombinedLabelWhenDimensionsShownSeparately()
    {
        // When a flattened report is displayed with "show dimensions separately", the visualization
        // replaces the 'label' column with the first dimension's value (here "google") and keeps the
        // full flattened label in 'combinedLabel' metadata. Two rows can therefore share the same
        // 'label' but differ by 'combinedLabel'.
        $table1 = new DataTable();

        $row1 = new DataTable\Row([DataTable\Row::COLUMNS => ['label' => 'google', 'nb_visits' => 5, 'nb_actions' => 10]]);
        $row1->setMetadata('combinedLabel', 'google - cpc');
        $table1->addRow($row1);

        $row2 = new DataTable\Row([DataTable\Row::COLUMNS => ['label' => 'google', 'nb_visits' => 7, 'nb_actions' => 20]]);
        $row2->setMetadata('combinedLabel', 'google - organic');
        $table1->addRow($row2);

        // the comparison table is fetched via the raw API and is still keyed by the combined label
        $table2 = $this->makeTable([
            ['label' => 'google - cpc', 'nb_visits' => 50, 'nb_actions' => 100],
            ['label' => 'google - organic', 'nb_visits' => 70, 'nb_actions' => 200],
        ]);

        $compareMetadata = [
            'compareSegment' => self::TEST_SEGMENT,
            'comparePeriod' => 'day',
            'compareDate' => '2012-03-04',
        ];

        $comparisonRowGenerator = new ComparisonRowGenerator('reportSegment', false, []);
        $comparisonRowGenerator->compareTables($compareMetadata, $table1, $table2);

        // each row must be matched to the comparison row sharing its *combined* label, not just "google".
        // before the fix both rows matched nothing (no "google" row in the comparison table) and every
        // comparison metric defaulted to 0.
        $rows = array_values($table1->getRows());

        $comparison1 = $rows[0]->getComparisons()->getFirstRow();
        $this->assertEquals(50, $comparison1->getColumn('nb_visits'));
        $this->assertEquals(100, $comparison1->getColumn('nb_actions'));

        $comparison2 = $rows[1]->getComparisons()->getFirstRow();
        $this->assertEquals(70, $comparison2->getColumn('nb_visits'));
        $this->assertEquals(200, $comparison2->getColumn('nb_actions'));
    }

    public function testCompareTablesShouldNotMatchRowWithEmptyLabelWhenTableHasNoRows()
    {
        $table1 = new DataTable();

        $table2 = $this->makeTable([
            ['label' => '', 'nb_visits' => 50],
            ['label' => 'row1', 'nb_visits' => 70],
        ]);

        $compareMetadata = [
            'compareSegment' => self::TEST_SEGMENT,
            'comparePeriod' => 'day',
            'compareDate' => '2012-03-04',
        ];

        $comparisonRowGenerator = new ComparisonRowGenerator('reportSegment', false, []);
        $comparisonRowGenerator->compareTables($compareMetadata, $table1, $table2);

        // the row added to an empty table has no label, it is not the row with the empty label
        $this->assertSame(1, $table1->getRowsCount());
        $comparison = $table1->getFirstRow()->getComparisons()->getFirstRow();
        $this->assertFalse($comparison->getColumn('nb_visits'));
    }

    private function makeTable(array $rows)
    {
        $table = new DataTable();
        $table->addRowsFromSimpleArray($rows);
        return $table;
    }

    private function makeTableMap(array $tableRows)
    {
        $result = new DataTable\Map();
        $result->setKeyName('date');
        foreach ($tableRows as $label => $rows) {
            $period = Factory::build('month', $label);

            $table = $this->makeTable($rows);
            $table->setMetadata('period', $period);

            $result->addTable($table, $period->getPrettyString());
        }
        return $result;
    }

    private function toXml(DataTable\DataTableInterface $table)
    {
        $renderer = new DataTable\Renderer\Xml();
        $renderer->setTable($table);
        return $renderer->render();
    }
}
