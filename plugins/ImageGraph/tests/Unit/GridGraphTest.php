<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\ImageGraph\tests\Unit;

use Piwik\Container\StaticContainer;
use Piwik\Filesystem;
use Piwik\Plugins\ImageGraph\API;
use Piwik\Plugins\ImageGraph\StaticGraph;
use Piwik\Plugins\ImageGraph\StaticGraph\GridGraph;
use Piwik\Tests\Framework\TestCase\UnitTestCase;
use ReflectionMethod;

/**
 * @group ImageGraph
 * @group GridGraphTest
 */
class GridGraphTest extends UnitTestCase
{
    /**
     * @var string
     */
    private $logoDir;

    public function setUp(): void
    {
        parent::setUp();

        $tmpDir = StaticContainer::get('path.tmp');
        Filesystem::mkdir($tmpDir . '/assets'); // resized logos are written there

        $this->logoDir = $tmpDir . '/GridGraphTest';
        Filesystem::mkdir($this->logoDir);
    }

    public function tearDown(): void
    {
        Filesystem::unlinkRecursive($this->logoDir, true);

        parent::tearDown();
    }

    /**
     * @dataProvider getOrdinateValueRanges
     */
    public function testGetOrdinateScaleBounds(float $min, float $max, array $expected): void
    {
        $method = new ReflectionMethod(GridGraph::class, 'getOrdinateScaleBounds');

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

    /**
     * @dataProvider getGraphTypesWithLegendLogos
     */
    public function testLegendLayoutUsesTheSizeOfTheResizedLogo(string $graphType): void
    {
        $expected = $this->renderGraphWithLogo($graphType, $this->createLogo(16, 12));
        $actual   = $this->renderGraphWithLogo($graphType, $this->createLogo(64, 48));

        $this->assertTrue($expected === $actual, 'A large logo should give the same graph as one that needs no resizing');
    }

    public function getGraphTypesWithLegendLogos(): array
    {
        return [
            [StaticGraph::GRAPH_TYPE_BASIC_LINE],
            [StaticGraph::GRAPH_TYPE_VERTICAL_BAR],
        ];
    }

    private function createLogo(int $width, int $height): string
    {
        $path  = $this->logoDir . '/logo_' . $width . 'x' . $height . '.png';
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 0, 0));
        imagepng($image, $path);

        return $path;
    }

    private function renderGraphWithLogo(string $graphType, string $logo): string
    {
        /** @var StaticGraph $graph */
        $graph = StaticGraph::factory($graphType);
        $graph->setWidth(500);
        $graph->setHeight(250);
        $graph->setFont(PIWIK_INCLUDE_PATH . '/plugins/ImageGraph/fonts/tahoma.ttf');
        $graph->setFontSize(API::DEFAULT_FONT_SIZE);
        $graph->setLegendFontSize(API::DEFAULT_FONT_SIZE);
        $graph->setShowLegend(true);
        $graph->setAliasedGraph(true);
        $graph->setAbscissaSeries(['Oct 5', 'Oct 12', 'Oct 19']);
        $graph->setAbscissaLogos([]);
        $graph->setOrdinateSeries(['first' => [1, 5, 3], 'second' => [2, 4, 6]]);
        $graph->setOrdinateLabels(['first' => 'Arizona', 'second' => 'Sonora']);
        $graph->setOrdinateLogos(['first' => $logo, 'second' => $logo]);
        $graph->setColors([]);
        $graph->setTextColor('222222');
        $graph->setBackgroundColor('FFFFFF');
        $graph->setGridColor('CCCCCC');
        $graph->renderGraph();

        ob_start();
        imagepng($graph->getRenderedImage());

        return ob_get_clean();
    }
}
