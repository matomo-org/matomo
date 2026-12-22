<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CoreVisualizations\tests\Integration;

use Piwik\API\DataTablePostProcessor;
use Piwik\API\Request;
use Piwik\DataTable;
use Piwik\DataTable\Row;
use Piwik\Plugins\CoreVisualizations\Visualizations\HtmlTable;
use Piwik\Plugins\CoreVisualizations\Visualizations\HtmlTable\AllColumns;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\ViewDataTable\Factory as ViewDataTableFactory;

/**
 * The table with all columns computes processed metrics (eg, actions per visit) itself, so its
 * export has to ask the API for them as well to match the displayed table.
 *
 * @group CoreVisualizations
 * @group AllColumnsExportTest
 */
class AllColumnsExportTest extends IntegrationTestCase
{
    private $idSite = 1;
    private $dateTime = '2014-01-05 00:00:00';

    public function setUp(): void
    {
        parent::setUp();

        // tracking a visit in the past requires an authenticated request, and IntegrationTestCase
        // does not create the super user its token belongs to
        Fixture::createSuperUser();

        if (!Fixture::siteCreated($this->idSite)) {
            Fixture::createWebsite($this->dateTime);
        }

        $_GET['idSite'] = $this->idSite;
        $_GET['date']   = '2014-01-05';
        $_GET['period'] = 'day';
    }

    public function tearDown(): void
    {
        unset($_GET['idSite'], $_GET['date'], $_GET['period']);

        parent::tearDown();
    }

    public function testExportOfTheTableWithAllColumnsContainsTheDisplayedProcessedMetrics(): void
    {
        $tracker = Fixture::getTracker($this->idSite, $this->dateTime, true, $useLocal = true);
        $tracker->setUrlReferrer('https://www.google.com/search?q=matomo');
        $tracker->setUrl('http://example.org/page-1');
        Fixture::checkResponse($tracker->doTrackPageView('Page 1'));
        $tracker->setForceVisitDateTime('2014-01-05 00:01:00');
        $tracker->setUrl('http://example.org/page-2');
        Fixture::checkResponse($tracker->doTrackPageView('Page 2'));

        $view = $this->buildRenderedView(AllColumns::ID);

        $table = Request::processRequest('Referrers.getReferrerType', array_merge([
            'idSite' => $this->idSite,
            'period' => 'day',
            'date'   => '2014-01-05',
            'format' => 'original',
        ], $view->config->export_parameters_to_modify));

        $row = $table->getFirstRow();
        $this->assertEquals(1, $row->getColumn('nb_visits'));
        $this->assertEquals(2, $row->getColumn('nb_actions'));
        $this->assertEquals(2, $row->getColumn('nb_actions_per_visit'), 'the export must contain the displayed actions per visit');
    }

    public function testExpandedExportOfTheTableWithAllColumnsContainsTheProcessedMetricsInSubtables(): void
    {
        $tracker = Fixture::getTracker($this->idSite, $this->dateTime, true, $useLocal = true);
        $tracker->setUrlReferrer('https://www.example.com/some/page');
        $tracker->setUrl('http://example.org/page-1');
        Fixture::checkResponse($tracker->doTrackPageView('Page 1'));
        $tracker->setForceVisitDateTime('2014-01-05 00:01:00');
        $tracker->setUrl('http://example.org/page-2');
        Fixture::checkResponse($tracker->doTrackPageView('Page 2'));

        $view = $this->buildRenderedView(AllColumns::ID, 'Referrers.getWebsites');

        $table = Request::processRequest('Referrers.getWebsites', array_merge([
            'idSite'   => $this->idSite,
            'period'   => 'day',
            'date'     => '2014-01-05',
            'format'   => 'original',
            'expanded' => 1,
        ], $view->config->export_parameters_to_modify));

        $row = $table->getFirstRow();
        $this->assertEquals('www.example.com', $row->getColumn('label'));
        $this->assertEquals(2, $row->getColumn('nb_actions_per_visit'));

        $subtable = $row->getSubtable();
        $this->assertNotEmpty($subtable, 'the expanded export must contain the subtable');
        $subtableRow = $subtable->getFirstRow();
        $this->assertEquals(1, $subtableRow->getColumn('nb_visits'));
        $this->assertEquals(2, $subtableRow->getColumn('nb_actions_per_visit'), 'the subtable rows must contain the displayed actions per visit');
    }

    public function testExpandedRequestAddsTheProcessedMetricsToTheSubtableOfTheSummaryRow(): void
    {
        $table = new DataTable();
        $row = new Row([Row::COLUMNS => ['label' => 'www.example.com', 'nb_visits' => 1, 'nb_actions' => 2]]);
        $row->setSubtable($this->buildSubtable());
        $table->addRow($row);
        $summaryRow = new Row([Row::COLUMNS => ['label' => DataTable::LABEL_SUMMARY_ROW, 'nb_visits' => 2, 'nb_actions' => 3]]);
        $summaryRow->setSubtable($this->buildSubtable());
        $table->addSummaryRow($summaryRow);

        $postProcessor = new DataTablePostProcessor('Referrers', 'getWebsites', [
            'filter_add_columns_when_show_all_columns' => 1,
            'expanded' => 1,
        ]);
        $postProcessor->applyProcessedMetricsGenericFilters($table);
        $postProcessor->computeProcessedMetrics($table);

        foreach ([$table->getFirstRow(), $table->getSummaryRow()] as $parentRow) {
            $subtable = $parentRow->getSubtable();
            $this->assertEquals(1, $subtable->getRowsCount(), 'the subtable row without visits is removed');
            $this->assertEquals(2, $subtable->getFirstRow()->getColumn('nb_actions_per_visit'));
        }
    }

    public function testTableWithAllColumnsRequestsTheProcessedMetricsForTheExport(): void
    {
        $view = $this->buildRenderedView(AllColumns::ID);

        $this->assertSame(1, $view->config->export_parameters_to_modify['filter_add_columns_when_show_all_columns']);
    }

    public function testNormalTableDoesNotRequestTheProcessedMetricsForTheExport(): void
    {
        $view = $this->buildRenderedView(HtmlTable::ID);

        $this->assertArrayNotHasKey('filter_add_columns_when_show_all_columns', $view->config->export_parameters_to_modify);
    }

    public function testTableWithAllColumnsDoesNotRequestTheProcessedMetricsWhenTheReportDisplaysOtherColumns(): void
    {
        // the event reports replace the displayed columns of the table with all columns with their own metrics
        $view = $this->buildRenderedView(AllColumns::ID, 'Events.getCategory');

        $this->assertNotContains('nb_actions_per_visit', $view->config->columns_to_display);
        $this->assertArrayNotHasKey('filter_add_columns_when_show_all_columns', $view->config->export_parameters_to_modify);
    }

    private function buildSubtable(): DataTable
    {
        $subtable = new DataTable();
        $subtable->addRowsFromSimpleArray([
            ['label' => 'http://www.example.com/page', 'nb_visits' => 1, 'nb_actions' => 2],
            ['label' => 'http://www.example.com/no-visit', 'nb_visits' => 0, 'nb_actions' => 0],
        ]);

        return $subtable;
    }

    private function buildRenderedView(string $viewDataTableId, string $apiMethod = 'Referrers.getReferrerType')
    {
        $view = ViewDataTableFactory::build(
            $viewDataTableId,
            $apiMethod,
            $controllerAction = $apiMethod,
            $forceDefault = true
        );

        // the report data itself is irrelevant for the export parameters, but the render hooks expect a loaded
        // table, and the displayed columns are final only once the visualization and report filters have run
        $table = new DataTable();
        $view->setDataTable($table);
        $view->beforeLoadDataTable();
        $view->beforeGenericFiltersAreAppliedToLoadedDataTable();
        foreach ($view->config->getPresentationFilters() as [$filter, $parameters]) {
            $table->filter($filter, $parameters);
        }
        $view->beforeRender();

        return $view;
    }
}
