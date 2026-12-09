<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\API\tests\Integration;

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
}
