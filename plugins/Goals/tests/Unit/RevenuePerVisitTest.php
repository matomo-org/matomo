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
use Piwik\Plugins\Goals\Columns\Metrics\RevenuePerVisit;
use Piwik\Tracker\GoalManager;

/**
 * @group Goals
 * @group RevenuePerVisit
 */
class RevenuePerVisitTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @dataProvider getRevenueFromGoalsTestData
     */
    public function testComputeKeepsTheDecimalsOfEachGoalsRevenue(array $goals, int $nbVisits, $expected)
    {
        $row = new Row([Row::COLUMNS => [
            Metrics::INDEX_NB_VISITS => $nbVisits,
            Metrics::INDEX_GOALS => $goals,
        ]]);

        $this->assertSame($expected, (new RevenuePerVisit())->compute($row));
    }

    public function getRevenueFromGoalsTestData(): array
    {
        return [
            'order and goal revenue with cents' => [
                [
                    GoalManager::IDGOAL_CART => [Metrics::INDEX_GOAL_REVENUE => 5020.22],
                    GoalManager::IDGOAL_ORDER => [Metrics::INDEX_GOAL_REVENUE => 3111.11],
                    1 => [Metrics::INDEX_GOAL_REVENUE => 10],
                ],
                3,
                1040.37,
            ],
            'goal revenue below one' => [
                [1 => [Metrics::INDEX_GOAL_REVENUE => 0.5]],
                1,
                0.5,
            ],
        ];
    }

    public function testComputeKeepsTheDecimalsOfTheRowRevenueWithoutGoals()
    {
        $row = new Row([Row::COLUMNS => [
            'nb_visits' => 4,
            'revenue' => 10.5,
        ]]);

        $this->assertSame(2.63, (new RevenuePerVisit())->compute($row));
    }

    public function testComputeDividesByConversionsWhenThereAreNoVisits()
    {
        $row = new Row([Row::COLUMNS => [
            Metrics::INDEX_NB_VISITS => 0,
            Metrics::INDEX_NB_CONVERSIONS => 2,
            Metrics::INDEX_GOALS => [1 => [Metrics::INDEX_GOAL_REVENUE => 7.5]],
        ]]);

        $this->assertSame(3.75, (new RevenuePerVisit())->compute($row));
    }
}
