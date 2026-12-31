<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\API\tests\Integration;

use Piwik\API\Request;
use Piwik\DataTable;
use Piwik\Plugins\API\RowEvolution;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group API
 * @group RowEvolutionTest
 * @group Plugins
 */
class RowEvolutionTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        Fixture::createWebsite('2014-01-01 00:00:00');
    }

    public function testGetRowEvolutionShouldTriggerAnExceptionIfReportHasNoDimension()
    {
        $this->expectException(\Exception::class);
        $this->expectDeprecationMessage("Reports like VisitsSummary.get which do not have a dimension are not supported by row evolution");
        $rowEvolution = new RowEvolution();
        $rowEvolution->getRowEvolution(1, 'day', 'last7', 'VisitsSummary', 'get');
    }

    public function testGetRowEvolutionShouldNotTriggerAnExceptionIfReportHasADimension()
    {
        $rowEvolution = new RowEvolution();
        $table = $rowEvolution->getRowEvolution(1, 'day', 'last7', 'Actions', 'getPageUrls');
        $this->assertNotEmpty($table);
    }

    public function testGetRowEvolutionReturnsTheRowOfEveryPeriodForANestedLabel(): void
    {
        $this->trackPageviewsOnConsecutiveDays();

        $rowEvolution = new RowEvolution();
        $result = $rowEvolution->getRowEvolution(1, 'day', '2014-01-02,2014-01-06', 'Actions', 'getPageUrls', 'dir>%2Fpage');

        $this->assertSame(
            ['2014-01-02' => 1, '2014-01-03' => 2, '2014-01-04' => 3, '2014-01-05' => 0, '2014-01-06' => 5],
            $this->getHitsPerPeriod($result['reportData'])
        );
    }

    public function testGetRowEvolutionReturnsTheRowsOfEveryPeriodForSeveralLabels(): void
    {
        $this->trackPageviewsOnConsecutiveDays();

        $rowEvolution = new RowEvolution();
        $result = $rowEvolution->getRowEvolution(1, 'day', '2014-01-02,2014-01-06', 'Actions', 'getPageUrls', ['dir>%2Fpage', '%2Fother']);

        $this->assertSame(
            ['2014-01-02' => [1, 1], '2014-01-03' => [2, 1], '2014-01-04' => [3, 1], '2014-01-05' => [0, 0], '2014-01-06' => [5, 1]],
            $this->getHitsPerPeriod($result['reportData'], ['nb_hits_0', 'nb_hits_1'])
        );
    }

    public function testGetRowEvolutionDoesNotKeepTheFullReportsInMemory(): void
    {
        $this->trackPageviewsOnConsecutiveDays();

        $manager = DataTable\Manager::getInstance();
        $lastTableIdBefore = $manager->getMostRecentTableId();

        $rowEvolution = new RowEvolution();
        $rowEvolution->getRowEvolution(1, 'day', '2014-01-02,2014-01-06', 'Actions', 'getPageUrls', 'dir>%2Fpage');

        // every day has at least two pages, so a table with more than one row is a full report
        for ($idTable = $lastTableIdBefore + 1; $idTable <= $manager->getMostRecentTableId(); $idTable++) {
            if (isset($manager[$idTable])) {
                $this->assertLessThanOrEqual(1, $manager[$idTable]->getRowsCount());
            }
        }
    }

    public function testGetRowEvolutionComparesEveryPeriodWithItsOwnComparedPeriod(): void
    {
        $this->trackPageviewsOnConsecutiveDays();

        $result = Request::processRequest('API.getRowEvolution', [
            'idSite' => 1,
            'period' => 'day',
            'date' => '2014-01-02,2014-01-04',
            'apiModule' => 'Actions',
            'apiAction' => 'getPageTitles',
            'label' => 'page',
            'labelSeries' => '1',
            'compare' => '1',
            'compareDates' => ['2014-01-04,2014-01-06'],
            'comparePeriods' => ['day'],
        ]);

        // the row of the compared series: 2014-01-04, 2014-01-05 and 2014-01-06
        $this->assertSame(
            ['2014-01-02' => 3, '2014-01-03' => 0, '2014-01-04' => 5],
            $this->getHitsPerPeriod($result['reportData'])
        );
    }

    /**
     * @dataProvider getRowEvolutionRequests
     * @param array<string, mixed> $parameters
     * @param array<string, array<string, int>> $expectedHits
     */
    public function testGetRowEvolutionKeepsTheTotalsOnlyWhenTheyAreUsed(array $parameters, array $expectedHits, bool $expectTotals): void
    {
        $this->trackPageviewsOnConsecutiveDays();

        $result = Request::processRequest('API.getRowEvolution', array_merge([
            'idSite' => 1,
            'period' => 'day',
            'apiModule' => 'Actions',
            'apiAction' => 'getPageTitles',
        ], $parameters));

        $hits = [];
        $periodsWithTotals = [];
        foreach ($result['reportData']->getDataTables() as $date => $table) {
            $row = $table->getFirstRow();
            $hits[$date] = $row ? array_map('intval', array_filter($row->getColumns(), static function ($column): bool {
                return str_starts_with((string) $column, 'nb_hits');
            }, ARRAY_FILTER_USE_KEY)) : [];
            $periodsWithTotals[$date] = !empty($table->getMetadata('totals'));
        }

        $this->assertSame($expectedHits, $hits);
        // only a labelled request that does not compare skips the totals, a comparison needs them
        $this->assertSame(array_fill_keys(array_keys($expectedHits), $expectTotals), $periodsWithTotals);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, array<string, int>>, bool}>
     */
    public function getRowEvolutionRequests(): iterable
    {
        $compare = ['compare' => '1', 'compareDates' => ['2014-01-04,2014-01-06'], 'comparePeriods' => ['day']];
        $compareOneDay = ['compare' => '1', 'compareDates' => ['2014-01-06,2014-01-06'], 'comparePeriods' => ['day']];

        // without a label every row is returned, ordered as in the first period: index 0 is 'other', 1 is 'page'
        $severalPeriodsBothPages = [
            '2014-01-02' => ['nb_hits_0' => 1, 'nb_hits_1' => 1],
            '2014-01-03' => ['nb_hits_0' => 1, 'nb_hits_1' => 2],
            '2014-01-04' => ['nb_hits_0' => 1, 'nb_hits_1' => 3],
        ];
        $onePeriodBothPages = ['2014-01-03' => ['nb_hits_0' => 1, 'nb_hits_1' => 2]];

        yield 'label, several periods' => [
            ['date' => '2014-01-02,2014-01-04', 'label' => 'page'],
            ['2014-01-02' => ['nb_hits' => 1], '2014-01-03' => ['nb_hits' => 2], '2014-01-04' => ['nb_hits' => 3]],
            false,
        ];
        yield 'label, one period' => [
            ['date' => '2014-01-03,2014-01-03', 'label' => 'page'],
            ['2014-01-03' => ['nb_hits' => 2]],
            false,
        ];
        yield 'label, comparing, several periods' => [
            ['date' => '2014-01-02,2014-01-04', 'label' => 'page'] + $compare,
            ['2014-01-02' => ['nb_hits' => 1], '2014-01-03' => ['nb_hits' => 2], '2014-01-04' => ['nb_hits' => 3]],
            true,
        ];
        yield 'label, comparing, one period' => [
            ['date' => '2014-01-03,2014-01-03', 'label' => 'page'] + $compareOneDay,
            ['2014-01-03' => ['nb_hits' => 2]],
            true,
        ];
        yield 'no label, several periods' => [
            ['date' => '2014-01-02,2014-01-04'],
            $severalPeriodsBothPages,
            true,
        ];
        yield 'no label, one period' => [
            ['date' => '2014-01-03,2014-01-03'],
            $onePeriodBothPages,
            true,
        ];
        yield 'no label, comparing, several periods' => [
            ['date' => '2014-01-02,2014-01-04'] + $compare,
            $severalPeriodsBothPages,
            true,
        ];
        yield 'no label, comparing, one period' => [
            ['date' => '2014-01-03,2014-01-03'] + $compareOneDay,
            $onePeriodBothPages,
            true,
        ];
    }

    private function trackPageviewsOnConsecutiveDays(): void
    {
        Fixture::createSuperUser();
        $tracker = Fixture::getTracker(1, '2014-01-02 10:00:00');

        // no visit on 2014-01-05
        foreach (['2014-01-02' => 1, '2014-01-03' => 2, '2014-01-04' => 3, '2014-01-06' => 5] as $day => $hits) {
            $tracker->setForceVisitDateTime($day . ' 10:00:00');
            $tracker->setUrl('http://example.org/other');
            Fixture::checkResponse($tracker->doTrackPageView('other'));

            for ($hit = 0; $hit < $hits; $hit++) {
                $tracker->setForceVisitDateTime($day . ' 10:0' . ($hit + 1) . ':00');
                $tracker->setUrl('http://example.org/dir/page');
                Fixture::checkResponse($tracker->doTrackPageView('page'));
            }
        }
    }

    /**
     * @param string[] $columns
     * @return array<string, int|int[]>
     */
    private function getHitsPerPeriod(DataTable\Map $reportData, array $columns = ['nb_hits']): array
    {
        $hits = [];
        foreach ($reportData->getDataTables() as $date => $table) {
            $row = $table->getFirstRow();
            $values = array_map(static function (string $column) use ($row): int {
                return $row ? (int) $row->getColumn($column) : 0;
            }, $columns);
            $hits[$date] = count($values) === 1 ? $values[0] : $values;
        }

        return $hits;
    }

    /**
     * @dataProvider getLabelLimits
     */
    public function testLabelsFromTheReportKeepTheReportOrderUpToTheLabelLimit(?string $filterLimit, int $expectedCount): void
    {
        $map = new DataTable\Map();
        $firstPeriodRows = [];
        $secondPeriodRows = [];
        for ($i = 0; $i < 150; $i++) {
            $firstPeriodRows[] = ['label' => 'page ' . $i, 'nb_hits' => 150 - $i];
            $secondPeriodRows[] = ['label' => 'page ' . ($i + 50), 'nb_hits' => 150 - $i];
        }
        $map->addTable(DataTable::makeFromSimpleArray($firstPeriodRows), '2014-01-02');
        $map->addTable(DataTable::makeFromSimpleArray($secondPeriodRows), '2014-01-03');

        $previousGet = $_GET;
        if ($filterLimit !== null) {
            $_GET['filter_limit'] = $filterLimit;
        } else {
            unset($_GET['filter_limit']);
        }

        try {
            $method = new \ReflectionMethod(RowEvolution::class, 'getLabelsFromDataTable');
            $method->setAccessible(true);
            $labels = $method->invoke(new RowEvolution(), $map, []);
        } finally {
            $_GET = $previousGet;
        }

        $expectedLabels = [];
        for ($i = 0; $i < $expectedCount; $i++) {
            $expectedLabels[] = 'page ' . $i;
        }
        $this->assertSame($expectedLabels, $labels);
    }

    /**
     * @return iterable<string, array{?string, int}>
     */
    public function getLabelLimits(): iterable
    {
        yield 'no filter_limit' => [null, 100];
        yield 'filter_limit -1' => ['-1', 100];
        yield 'filter_limit 0' => ['0', 0];
        yield 'filter_limit 7' => ['7', 7];
        yield 'filter_limit 100' => ['100', 100];
        yield 'filter_limit 150' => ['150', 100];
    }

    /**
     * @dataProvider getMinMaxSeries
     * @param float[] $values
     */
    public function testMinAndMaxSkipOnlyTheLeadingZeros(array $values, float $expectedMin, float $expectedMax): void
    {
        $map = new DataTable\Map();
        foreach ($values as $index => $value) {
            $map->addTable(DataTable::makeFromSimpleArray([['metric' => $value]]), (string) $index);
        }
        $metadata = ['metrics' => ['metric' => 'Metric']];

        $method = new \ReflectionMethod(RowEvolution::class, 'enhanceRowEvolutionMetaData');
        $method->setAccessible(true);
        $method->invokeArgs(new RowEvolution(), [&$metadata, $map]);

        $this->assertSame($expectedMin, $metadata['metrics']['metric']['min']);
        $this->assertSame($expectedMax, $metadata['metrics']['metric']['max']);
    }

    public function getMinMaxSeries(): iterable
    {
        yield 'positive values after a zero' => [[0, 5, 0, 3], 0.0, 5.0];
        yield 'never above zero' => [[0, -800, -229], -800.0, -229.0];
        yield 'negative values before the first positive one' => [[-4, 2, 6], -4.0, 6.0];
    }
}
