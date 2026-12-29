<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\CoreHome;

use Piwik\Container\StaticContainer;
use Piwik\DataTable;
use Piwik\DataTable\Map;
use Piwik\Http\BadRequestException;
use Piwik\NoAccessException;
use Piwik\Piwik;
use Piwik\Plugins\CoreHome\Controller;
use Piwik\Plugins\CoreHome\DataTableRowAction\MultiRowEvolution;
use Piwik\Plugins\CoreHome\DataTableRowAction\RowEvolution;
use Piwik\Plugins\CoreVisualizations\Visualizations\JqplotGraph\Evolution\Config as EvolutionVizConfig;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\View;

/**
 * @group CoreHome
 * @group RowEvolution
 */
class RowEvolutionTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        FakeAccess::clearAccess($superUser = true);
        Fixture::createWebsite('2014-01-01 00:00:00');
        $_GET['idSite'] = 1;
        $_GET['date'] = '2014-01-01';
        $_GET['period'] = 'day';
    }

    public function tearDown(): void
    {
        unset($_GET['idSite'], $_GET['date'], $_GET['period'], $_GET['apiMethod'], $_GET['label']);
        unset($_GET['compareSegments'], $_GET['comparePeriods'], $_GET['compareDates']);
        Fixture::resetTranslations();
        parent::tearDown();
    }

    public function testGetRowEvolutionGraphKeepsGraphLabelResetSeparateFromExportLabel(): void
    {
        $rowEvolution = (new \ReflectionClass(RowEvolution::class))->newInstanceWithoutConstructor();

        $this->setProperty($rowEvolution, 'apiMethod', 'Referrers.getWebsites');
        $this->setProperty($rowEvolution, 'label', '@referrer.com');
        $this->setProperty($rowEvolution, 'graphType', 'graphEvolution');
        $this->setProperty($rowEvolution, 'dataTable', new Map());
        $this->setProperty($rowEvolution, 'availableMetrics', []);

        $view = $rowEvolution->getRowEvolutionGraph();

        $this->assertSame('', $view->requestConfig->request_parameters_to_modify['label']);
        $this->assertSame('@referrer.com', $view->config->export_parameters_to_modify['label']);
        $this->assertFalse($view->config->show_flatten_table_export);
    }

    /**
     * @dataProvider getFractionDigitsData
     */
    public function testGetFractionDigitsShortensLongFloatsButKeepsSmallValuesVisible($value, int $expected): void
    {
        $rowEvolution = (new \ReflectionClass(RowEvolution::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(RowEvolution::class, 'getFractionDigits');

        $this->assertSame($expected, $method->invoke($rowEvolution, $value));
    }

    public function getFractionDigitsData(): array
    {
        return [
            [42, 0],
            ['7.5', 1],
            [7.66, 2],
            [1.234, 3],
            [7.664999999991, 2],
            [0.33333333333333, 2],
            [0.004, 3],
            [0.0043333333333, 4],
            [-0.0043333333333, 4],
            [0.00005, 5],
            [0.0000123456789, 6],
        ];
    }

    public function testFormatMetricValueKeepsTheDefaultFormattingWhenNoPluginFormatsTheMetric(): void
    {
        $this->assertSame('7.66%', $this->formatMetricValue(7.664999, 'bounce_rate', '%', 2, false));
        $this->assertSame('6.00€', $this->formatMetricValue(6, 'revenue', '€', 2, true));
        $this->assertSame('6€', $this->formatMetricValue(6, 'revenue', '€', 2, false));
    }

    public function testFormatMetricValueUsesThePluginFormattingWithoutTheUnit(): void
    {
        Piwik::addAction('Metrics.formatEvolutionValue', function (&$formatted, $value, $column, $idSite): void {
            if ($column === 'custom_metric_1' && $idSite === 1) {
                $formatted = number_format($value * 100) . ' %';
            }
        });

        $this->assertSame('80 %', $this->formatMetricValue(0.8, 'custom_metric_1', '%', 2, false));
        $this->assertSame('0.80%', $this->formatMetricValue(0.8, 'custom_metric_2', '%', 2, true));
    }

    public function testMultiRowEvolutionEscapesThePluginFormattingAndPassesTheRequestedColumn(): void
    {
        Fixture::loadAllTranslations();
        Piwik::addAction('Metrics.formatEvolutionValue', function (&$formatted, $value, $column): void {
            if ($column === 'custom_metric_1') {
                $formatted = '<b>' . $value . '</b> &';
            }
        });

        $rowEvolution = new class extends MultiRowEvolution {
            public function __construct()
            {
            }

            protected function getSparkline($metric)
            {
                return '';
            }
        };
        $this->setProperty($rowEvolution, 'idSite', 1);
        $this->setProperty($rowEvolution, 'metric', 'custom_metric_1');
        $this->setProperty($rowEvolution, 'availableMetrics', [
            'custom_metric_1_0' => ['name' => 'Row A', 'min' => 1, 'max' => 2],
        ]);
        $this->setProperty($rowEvolution, 'dataTable', $this->makeEvolutionMap('custom_metric_1_0', 1, 2));

        $method = new \ReflectionMethod(RowEvolution::class, 'getMetricsToggles');
        $toggle = $method->invoke($rowEvolution)[0];

        $this->assertStringContainsString('&lt;b&gt;1&lt;/b&gt; &amp;', $toggle['details']);
        $this->assertStringContainsString('&lt;b&gt;2&lt;/b&gt; &amp;', $toggle['details']);
        $this->assertStringContainsString('<b>1</b> &', $toggle['minmax']);
    }

    private function makeEvolutionMap(string $metric, int $first, int $last): Map
    {
        $map = new Map();
        foreach (['2014-01-01' => $first, '2014-01-02' => $last] as $date => $value) {
            $table = new DataTable();
            $table->addRowFromSimpleArray(['label' => 'Row A', $metric => $value]);
            $map->addTable($table, $date);
        }

        return $map;
    }

    private function formatMetricValue($value, string $metric, string $unit, int $fractionDigits, bool $keepTrailingZeros): string
    {
        Fixture::loadAllTranslations();
        $rowEvolution = (new \ReflectionClass(RowEvolution::class))->newInstanceWithoutConstructor();
        $this->setProperty($rowEvolution, 'idSite', 1);
        $method = new \ReflectionMethod(RowEvolution::class, 'formatMetricValue');

        return $method->invoke($rowEvolution, $value, $metric, $unit, $fractionDigits, $keepTrailingZeros);
    }

    /**
     * A plugin whose report configureView adds an identifier to
     * request_parameters_to_modify (as plugin-CustomReports does with
     * idCustomReport) must still see that identifier reach the export URL
     * even when RowEvolution has populated export_parameters_to_modify['label'].
     * The _dataTableActions.twig template must merge the two maps, not pick one.
     */
    public function testDataTableActionsTemplateMergesRequestAndExportParameters(): void
    {
        $view = new View('@CoreHome/_dataTableActions');
        $view->properties = [
            // Simulates a plugin's configureView contribution.
            'request_parameters_to_modify' => ['idDummyReport' => 42, 'label' => ''],
            // Simulates RowEvolution::getRowEvolutionGraph overriding the label for exports.
            'export_parameters_to_modify'  => ['label' => '@rowLabel'],
            'show_footer'                  => true,
            'show_footer_icons'            => true,
            'title'                        => '',
            'apiMethodToRequestDataTable'  => 'Referrers.getWebsites',
            'max_export_filter_limit'      => 100,
            'show_export'                  => true,
            'show_export_as_image_icon'    => false,
            'hide_annotations_view'        => true,
            'show_search'                  => false,
            'report_id'                    => 'test',
            'show_flatten_table'           => false,
            'report_supports_flatten'      => false,
            'show_flatten_table_export'    => false,
            'show_periods'                 => false,
            'translations'                 => [],
        ];
        $view->footerIcons = [];
        $view->clientSideParameters = ['viewDataTable' => 'table'];
        $view->hasMultipleDimensions = false;
        $view->isDataTableEmpty = false;
        $view->isComparing = false;

        $html = $view->render();

        $this->assertSame(1, preg_match('/data-report-actions="([^"]*)"/', $html, $matches));
        $config = json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5), true);

        $this->assertIsArray($config);
        $this->assertSame(42, $config['requestParams']['idDummyReport']);
        $this->assertSame('@rowLabel', $config['requestParams']['label']);
    }

    public function testGetRowEvolutionGraphDisablesForecastForEvolutionConfig(): void
    {
        $rowEvolution = (new \ReflectionClass(RowEvolution::class))->newInstanceWithoutConstructor();

        $this->setProperty($rowEvolution, 'apiMethod', 'Referrers.getWebsites');
        $this->setProperty($rowEvolution, 'label', '@referrer.com');
        $this->setProperty($rowEvolution, 'graphType', 'graphEvolution');
        $this->setProperty($rowEvolution, 'dataTable', new Map());
        $this->setProperty($rowEvolution, 'availableMetrics', []);

        $view = $rowEvolution->getRowEvolutionGraph();

        // Row evolution popovers run with a label filter, so letting the forecast
        // precompute fire would trigger 70 days of daily (plus multi-year monthly)
        // sub-period API fetches per render -- each pulling subtable blobs for the
        // selected row. The forecast is otherwise always active, so disable_forecast=true
        // is the hard gate that keeps the popover cheap; show_forecast=false is set
        // alongside it so the empty payload short-circuit also holds.
        $this->assertInstanceOf(EvolutionVizConfig::class, $view->config);
        $this->assertFalse($view->config->show_forecast);
        $this->assertTrue($view->config->disable_forecast);
    }

    public function testRowEvolutionPopoverRequiresViewAccessForTheSite(): void
    {
        FakeAccess::clearAccess($superUser = false, $idSitesAdmin = [], $idSitesView = [], $identity = 'aUser');
        $_GET['apiMethod'] = 'Actions.getPageUrls';
        $_GET['label'] = 'index';

        $this->expectException(NoAccessException::class);

        $this->makeController()->getRowEvolutionPopover();
    }

    public function testRowEvolutionPopoverLetsAUserWithViewAccessPassTheAccessCheck(): void
    {
        FakeAccess::clearAccess($superUser = false, $idSitesAdmin = [], $idSitesView = [1], $identity = 'aUser');
        $_GET['label'] = 'index';

        // the missing apiMethod is only reported once the access check passed
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Parameter apiMethod not set.');

        $this->makeController()->getRowEvolutionPopover();
    }

    /**
     * @dataProvider getMalformedRowEvolutionRequests
     *
     * @param array<string, mixed> $params
     */
    public function testRowEvolutionPopoverAnswersWithBadRequestForAMalformedRequest(array $params, string $message): void
    {
        $_GET = array_merge($_GET, ['apiMethod' => 'Actions.getPageUrls', 'label' => 'index'], $params);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage($message);

        $this->makeController()->getRowEvolutionPopover();
    }

    public static function getMalformedRowEvolutionRequests(): iterable
    {
        yield 'missing apiMethod' => [['apiMethod' => ''], 'Parameter apiMethod not set.'];
        yield 'missing label' => [['label' => ''], 'Expected label to be an array'];
        yield 'empty label' => [['label' => ['']], 'Parameter label not set.'];
        yield 'invalid date' => [['date' => 'garbage'], 'Expected date to be an instance of \\Piwik\\Date'];
        yield 'more compared segments than the limit' => [
            [
                'compareSegments' => [
                    'browserCode==ff',
                    'browserCode==ch',
                    'deviceType==smartphone',
                    'deviceType==tablet',
                    'visitorType==new',
                    'visitorType==returning',
                ],
            ],
            'General_MaximumNumberOfSegmentsComparedIs',
        ];
        yield 'more compared periods than the limit' => [
            [
                'comparePeriods' => ['day', 'day', 'day', 'day', 'day', 'day'],
                'compareDates' => ['2014-01-02', '2014-01-03', '2014-01-04', '2014-01-05', '2014-01-06', '2014-01-07'],
            ],
            'General_MaximumNumberOfPeriodsComparedIs',
        ];
        yield 'compared periods without dates' => [
            ['comparePeriods' => ['week'], 'compareDates' => []],
            'General_CompareDatesParamMustMatchComparePeriods',
        ];
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
        ];
    }

    private function makeController(): Controller
    {
        // the controller reads idSite and date from the request when it is created
        return StaticContainer::getContainer()->make(Controller::class);
    }

    private function setProperty(object $instance, string $propertyName, $value): void
    {
        $property = new \ReflectionProperty($instance, $propertyName);
        $property->setAccessible(true);
        $property->setValue($instance, $value);
    }
}
