<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\ImageGraph\tests\Unit;

use Piwik\Plugins\ImageGraph\API;
use Piwik\Plugins\ImageGraph\StaticGraph\Evolution;
use ReflectionProperty;

/**
 * @group ImageGraph
 * @group StaticGraphTest
 */
class StaticGraphTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @dataProvider getFontSizes
     */
    public function testSetFontSizeUsesSupportedSize($fontSize, $expected): void
    {
        $graph = new Evolution();
        $graph->setFontSize($fontSize);

        $this->assertSame($expected, $this->getPropertyValue($graph, 'fontSize'));
    }

    public function getFontSizes(): array
    {
        return [
            [API::DEFAULT_FONT_SIZE, API::DEFAULT_FONT_SIZE],
            [12, 12],
            ['14', '14'],
            [API::MIN_FONT_SIZE, API::MIN_FONT_SIZE],
            [API::MAX_FONT_SIZE, API::MAX_FONT_SIZE],
            [API::MAX_FONT_SIZE + 1, API::MAX_FONT_SIZE],
            ['auto', API::DEFAULT_FONT_SIZE],
            ['', API::DEFAULT_FONT_SIZE],
        ];
    }

    /**
     * @dataProvider getLegendFontSizes
     */
    public function testSetLegendFontSizeUsesSupportedSize($legendFontSize, $expected): void
    {
        $graph = new Evolution();
        $graph->setLegendFontSize($legendFontSize);

        $this->assertSame($expected, $this->getPropertyValue($graph, 'legendFontSize'));
    }

    public function getLegendFontSizes(): array
    {
        $defaultLegendFontSize = API::DEFAULT_FONT_SIZE + API::DEFAULT_LEGEND_FONT_SIZE_OFFSET;
        $maxLegendFontSize = API::MAX_FONT_SIZE + API::DEFAULT_LEGEND_FONT_SIZE_OFFSET;

        return [
            [$defaultLegendFontSize, $defaultLegendFontSize],
            [14, 14],
            ['16', '16'],
            [$maxLegendFontSize, $maxLegendFontSize],
            [$maxLegendFontSize + 1, $maxLegendFontSize],
            ['auto', $defaultLegendFontSize],
            [false, $defaultLegendFontSize],
        ];
    }

    private function getPropertyValue(Evolution $graph, string $name)
    {
        $property = new ReflectionProperty($graph, $name);
        $property->setAccessible(true);

        return $property->getValue($graph);
    }
}
