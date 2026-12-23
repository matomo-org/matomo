<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\API\tests\Integration\Filter;

use Piwik\API\Request;
use Piwik\DataTable;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\ViewDataTable\Factory as ViewDataTableFactory;

/**
 * Covers comparing a report whose table is searched: the compared reports have to return the rows
 * the searched table shows, whatever column the search of the displayed table uses.
 *
 * @group API
 * @group DataComparisonFilter
 */
class DataComparisonFilterSearchTest extends IntegrationTestCase
{
    private const DATE = '2010-01-03';
    private const COMPARE_DATE = '2010-01-04';

    /**
     * Number of events to track per day, by event name and action.
     */
    private const EVENTS = [
        self::DATE => ['Rente' => ['click' => 3, 'view' => 2], 'Laan' => ['click' => 1, 'view' => 1]],
        self::COMPARE_DATE => ['Rente' => ['click' => 1, 'view' => 4], 'Laan' => ['click' => 2]],
    ];

    private int $idSite;

    private array $originalGet;

    public function setUp(): void
    {
        parent::setUp();
        $this->originalGet = $_GET;

        // tracking a visit in the past requires an authenticated request, and IntegrationTestCase
        // does not create the super user its token belongs to
        Fixture::createSuperUser();
        $this->idSite = Fixture::createWebsite('2010-01-01 00:00:00');
        $this->trackEvents();
    }

    public function tearDown(): void
    {
        $_GET = $this->originalGet;
        parent::tearDown();
    }

    public function testSearchedFlatTableWithSeparateDimensionsShowsComparedValues(): void
    {
        $table = $this->renderEventNamesTable([
            'flat' => 1,
            'show_dimensions' => 1,
            'filter_column' => 'combinedLabel',
            'filter_pattern' => 'Rente',
        ]);

        $actual = [];
        foreach ($table->getRows() as $row) {
            $combinedLabel = $row->getMetadata('combinedLabel');
            $this->assertNotFalse($combinedLabel, 'the dimensions should be shown separately');
            $actual[$combinedLabel] = $this->getComparedEvents($row);
        }

        $this->assertEquals(['Rente - click' => [3, 1], 'Rente - view' => [2, 4]], $actual);
    }

    public function testSearchedFlatTableShowsComparedValues(): void
    {
        $actual = $this->getComparedEventsByLabel(['flat' => 1, 'filter_pattern' => 'Rente']);

        $this->assertEquals(['Rente - click' => [3, 1], 'Rente - view' => [2, 4]], $actual);
    }

    public function testRecursivelySearchedTableComparesRowsWithoutMatchInComparedPeriod(): void
    {
        $table = $this->requestEventNames([
            'expanded' => 1,
            'filter_column_recursive' => 'label',
            'filter_pattern_recursive' => 'view',
        ]);

        $actual = [];
        $actualActions = [];
        foreach ($table->getRows() as $row) {
            $label = $row->getColumn('label');
            $actual[$label] = $this->getComparedEvents($row);

            foreach ($row->getSubtable()->getRows() as $actionRow) {
                $actualActions[$label . ' - ' . $actionRow->getColumn('label')] = $this->getComparedEvents($actionRow);
            }
        }

        // 'Laan' only has a 'view' event on the first day, its row still compares all its events
        $this->assertEquals(['Rente' => [5, 5], 'Laan' => [2, 2]], $actual);
        $this->assertEquals(['Rente - view' => [2, 4], 'Laan - view' => [1, 0]], $actualActions);
    }

    public function testRecursivelySearchedRenderedTableShowsComparedValues(): void
    {
        // like the browser, the request has no 'expanded' parameter: the view adds it to its own request only
        $table = $this->renderEventNamesTable([
            'filter_column_recursive' => 'label',
            'filter_pattern_recursive' => 'view',
        ]);

        $actual = [];
        foreach ($table->getRows() as $row) {
            $actual[$row->getColumn('label')] = $this->getComparedEvents($row);
        }

        $this->assertEquals(['Rente' => [5, 5], 'Laan' => [2, 2]], $actual);
    }

    public function testComparedTotalsRowsAreNotFilteredBySearch(): void
    {
        $searched = $this->requestEventNames(['keep_totals_row' => 1, 'filter_pattern' => 'Rente']);

        $this->assertSame(['Rente'], $searched->getColumn('label'));
        $this->assertFalse($searched->getMetadata(DataTable::TOTALS_ROW_IS_FILTERED_METADATA_NAME));
        $this->assertSame(7, (int) $searched->getTotalsRow()->getColumn('nb_events'));
        $this->assertEquals([7, 7], $this->getComparedEvents($searched->getTotalsRow()));
    }

    public function testComparedRowsAreNotExcludedAsLowPopulation(): void
    {
        $actual = $this->getComparedEventsByLabel([
            'flat' => 1,
            'filter_excludelowpop' => 'nb_events',
            'filter_excludelowpop_value' => 2,
        ]);

        // 'Rente - click' only has 1 event on the compared day
        $this->assertEquals(['Rente - click' => [3, 1], 'Rente - view' => [2, 4]], $actual);
    }

    /**
     * @return array<string, array<int>>
     */
    private function getComparedEventsByLabel(array $params): array
    {
        $result = [];
        foreach ($this->requestEventNames($params)->getRows() as $row) {
            $result[$row->getColumn('label')] = $this->getComparedEvents($row);
        }

        return $result;
    }

    /**
     * @return array<int>
     */
    private function getComparedEvents(DataTable\Row $row): array
    {
        $comparisons = $row->getComparisons();
        $this->assertNotEmpty($comparisons, 'the row should have comparison rows');

        return array_map('intval', $comparisons->getColumn('nb_events'));
    }

    private function requestEventNames(array $params): DataTable
    {
        // the compared reports are requested with the parameters of the current request
        $_GET = $params + $this->getCompareParams() + [
            'filter_limit' => -1,
            'compare' => 1,
            'format_metrics' => 0,
        ];

        return Request::processRequest('Events.getName', $_GET);
    }

    private function renderEventNamesTable(array $params): DataTable
    {
        $_GET = $params + $this->getCompareParams() + [
            'module' => 'Events',
            'action' => 'getName',
            'viewDataTable' => 'table',
            'filter_limit' => -1,
        ];

        $view = ViewDataTableFactory::build('table', 'Events.getName', 'Events.getName');
        $view->render();

        return $view->getDataTable();
    }

    private function trackEvents(): void
    {
        foreach (self::EVENTS as $date => $names) {
            $tracker = Fixture::getTracker($this->idSite, $date . ' 10:00:00', $defaultInit = true, $useLocal = true);
            $tracker->setUrl('http://example.org/');

            foreach ($names as $name => $actions) {
                foreach ($actions as $action => $count) {
                    for ($i = 0; $i < $count; ++$i) {
                        Fixture::checkResponse($tracker->doTrackEvent('Loan', $action, $name));
                    }
                }
            }
        }
    }

    private function getCompareParams(): array
    {
        return [
            'idSite' => $this->idSite,
            'period' => 'day',
            'date' => self::DATE,
            'comparePeriods' => ['day'],
            'compareDates' => [self::COMPARE_DATE],
        ];
    }
}
