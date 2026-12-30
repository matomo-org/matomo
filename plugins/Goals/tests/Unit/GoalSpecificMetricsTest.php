<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Goals\tests\Unit;

use Piwik\DataTable\Row;
use Piwik\Metrics;
use Piwik\Piwik;
use Piwik\Plugins\Goals\Columns\Metrics\GoalSpecific\ConversionEntryRate;
use Piwik\Plugins\Goals\Columns\Metrics\GoalSpecific\ConversionRate;
use Piwik\Plugins\Goals\Columns\Metrics\GoalSpecific\RevenuePerEntry;
use Piwik\Plugins\Goals\Columns\Metrics\GoalSpecific\RevenuePerVisit;
use Piwik\Tracker\GoalManager;

/**
 * @group Goals
 * @group GoalSpecificMetrics
 */
class GoalSpecificMetricsTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @dataProvider getGoalKeyTestData
     */
    public function testComputeReadsTheMetricsOfTheRequestedGoal($idGoal, $goalKey)
    {
        $row = $this->buildRow(
            [Metrics::INDEX_NB_VISITS => 8],
            [
                $goalKey => [Metrics::INDEX_GOAL_NB_CONVERSIONS => 2],
                5 => [Metrics::INDEX_GOAL_NB_CONVERSIONS => 6],
            ]
        );

        $this->assertSame(0.25, (new ConversionRate(null, $idGoal))->compute($row));
    }

    public function getGoalKeyTestData(): array
    {
        return [
            'goal id written as idgoal=' => [1, 'idgoal=1'],
            'abandoned cart label' => [Piwik::LABEL_ID_GOAL_IS_ECOMMERCE_CART, GoalManager::IDGOAL_CART],
        ];
    }

    public function testComputeReturnsZeroWhenTheGoalHasNoMetricsInTheRow()
    {
        $row = $this->buildRow(
            [Metrics::INDEX_NB_VISITS => 8],
            [5 => [Metrics::INDEX_GOAL_NB_CONVERSIONS => 6]]
        );

        $this->assertEquals(0, (new ConversionRate(null, 1))->compute($row));
    }

    public function testRevenuePerVisitDividesByConversionsWhenThereAreNoVisits()
    {
        $row = $this->buildRow([Metrics::INDEX_NB_VISITS => 0], [
            1 => [
                Metrics::INDEX_GOAL_NB_CONVERSIONS => 2,
                Metrics::INDEX_GOAL_REVENUE => 7.5,
            ],
        ]);

        $this->assertSame(3.75, (new RevenuePerVisit(null, 1))->compute($row));
    }

    public function testRevenuePerEntryDividesByConversionsWhenThereAreNoEntrances()
    {
        $row = $this->buildRow(['entry_nb_visits' => 0], [
            1 => [
                Metrics::INDEX_GOAL_NB_CONVERSIONS => 2,
                Metrics::INDEX_GOAL_REVENUE => 7.5,
            ],
        ]);

        $this->assertSame(3.75, (new RevenuePerEntry(null, 1))->compute($row));
    }

    /**
     * @dataProvider getConversionEntryRateTestData
     */
    public function testConversionEntryRate($entrances, $expected)
    {
        $row = $this->buildRow(['entry_nb_visits' => $entrances], [
            1 => [Metrics::INDEX_GOAL_NB_CONVERSIONS_ENTRY => 1],
        ]);

        $this->assertSame($expected, (new ConversionEntryRate(null, 1))->compute($row));
    }

    public function getConversionEntryRateTestData(): array
    {
        return [
            'rate keeps three decimals' => [3, 0.333],
            'no entrances' => [0, 0],
        ];
    }

    private function buildRow(array $columns, array $goals): Row
    {
        $columns[Metrics::INDEX_GOALS] = $goals;

        return new Row([Row::COLUMNS => $columns]);
    }
}
