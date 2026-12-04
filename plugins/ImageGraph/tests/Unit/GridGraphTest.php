<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\ImageGraph\tests\Unit;

use Piwik\Plugins\ImageGraph\StaticGraph\GridGraph;
use ReflectionMethod;

/**
 * @group ImageGraph
 * @group GridGraphTest
 */
class GridGraphTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @dataProvider getOrdinateValueRanges
     */
    public function testGetOrdinateScaleBounds(float $min, float $max, array $expected): void
    {
        $method = new ReflectionMethod(GridGraph::class, 'getOrdinateScaleBounds');
        $method->setAccessible(true);

        $this->assertEquals($expected, $method->invoke(null, $min, $max));
    }

    public function getOrdinateValueRanges(): array
    {
        return [
            [0, 35, [0, 40]],
            [0, 7, [0, 7]],
            [0, 0, [0, 0]],
            [-5, 50, [-50, 50]],
            [-35, 12, [-40, 40]],
            [-8, 0, [-8, 0]],
            [-35, 0, [-40, 0]],
        ];
    }
}
