<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Transitions\tests\Integration;

use Piwik\Archive;
use Piwik\Archive\ArchiveInvalidator;
use Piwik\ArchiveProcessor;
use Piwik\ArchiveProcessor\Loader;
use Piwik\ArchiveProcessor\Parameters;
use Piwik\ArchiveProcessor\Rules;
use Piwik\Cache;
use Piwik\Common;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\DataAccess\ArchiveTableCreator;
use Piwik\DataAccess\ArchiveWriter;
use Piwik\DataAccess\LogAggregator;
use Piwik\DataTable;
use Piwik\Date;
use Piwik\Db;
use Piwik\Metrics;
use Piwik\Period\Factory as PeriodFactory;
use Piwik\Piwik;
use Piwik\Plugins\SegmentEditor\API as SegmentEditorAPI;
use Piwik\Plugins\Transitions\API;
use Piwik\Plugins\Transitions\PreprocessedPages\Records;
use Piwik\Plugins\Transitions\PreprocessedPages\Service;
use Piwik\Plugins\Transitions\RecordBuilders\PageTransitions;
use Piwik\Segment;
use Piwik\Site;
use Piwik\Tests\Fixtures\SomeVisitsManyPageviewsWithTransitions;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Action;

/**
 * @group Transitions
 * @group PreprocessedPagesArchivingTest
 * @group Plugins
 */
class PreprocessedPagesArchivingTest extends IntegrationTestCase
{
    /**
     * @var SomeVisitsManyPageviewsWithTransitions
     */
    public static $fixture;

    private const PAGE_URL = 'http://example.org/page/one.html';
    private const OTHER_PAGE_URL = 'http://example.org/sub/dir/page2.html';
    private const DAY = '2010-03-06';
    private const LATER_DAY = '2010-03-14';
    private const SEGMENT = 'referrerType==website';

    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);
        // tracking in the past needs a token
        $fixture->createSuperUser = true;
    }

    public function tearDown(): void
    {
        unset($_GET['trigger'], $_GET['pluginOnly'], $_GET['requestedReport']);

        parent::tearDown();
    }

    public function testNoRecordsForAWebsiteWithoutSelectedPages(): void
    {
        $this->archive('day', self::DAY);

        self::assertSame([], $this->getStoredRecordNames(1, self::DAY));
    }

    public function testDayRecordsAreBuiltForSelectedPagesOnly(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);

        $this->archive('day', self::DAY);

        self::assertSame($this->getExpectedRecordNames($idPage), $this->getStoredRecordNames(1, self::DAY));
    }

    public function testDayRecordsEqualTheRawLogQuery(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);

        self::assertSame($this->getRawReport('day', self::DAY), $this->getStoredReport($idPage, 'day', self::DAY));
    }

    public function testDayRecordsOfASegmentEqualTheRawLogQuery(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);

        $stored = $this->getStoredReport($idPage, 'day', self::DAY, self::SEGMENT);

        self::assertSame($this->getRawReport('day', self::DAY, self::SEGMENT), $stored);
        self::assertNotSame($this->getStoredReport($idPage, 'day', self::DAY), $stored);
    }

    public function testDayRecordsEqualTheRawLogQueryForMorePagesThanOneQueryTakes(): void
    {
        // one visit through 22 pages, more than each query and the day's queries take at once
        Config::setSetting('Transitions', 'max_preprocessed_pages', 30);
        $pageUrls = [];
        $tracker = Fixture::getTracker(1, self::DAY . ' 15:00:00', $defaultInit = true);
        $tracker->setUrlReferrer('http://a.example/x');
        for ($i = 0; $i < 22; $i++) {
            $pageUrls[$i] = 'http://example.org/many/' . $i . '.html';
            $tracker->setForceVisitDateTime(Date::factory(self::DAY . ' 15:00:00')->addPeriod($i, 'minute')->getDatetime());
            $tracker->setUrl($pageUrls[$i]);
            Fixture::checkResponse($tracker->doTrackPageView('many ' . $i));
        }

        $idPages = [];
        foreach ($pageUrls as $i => $pageUrl) {
            $idPages[$i] = $this->selectPage($pageUrl);
        }

        foreach ([0, 8, 12, 16, 19, 20, 21] as $i) {
            self::assertSame($this->getRawReport('day', self::DAY, '', $pageUrls[$i]), $this->getStoredReport($idPages[$i], 'day', self::DAY), $pageUrls[$i]);
        }
    }

    public function testNumericRecordsAreWrittenWhenThePageHasNoData(): void
    {
        // tracked on the first day only, while the website has visits on the later day too
        $idPage = $this->selectPage('http://example.org/page3.html');

        $this->archive('day', self::LATER_DAY);

        $numerics = Db::fetchAll(
            'SELECT name, value FROM ' . Common::prefixTable('archive_numeric_2010_03')
            . ' WHERE idsite = 1 AND period = 1 AND date1 = ? AND name LIKE ? ORDER BY name',
            [self::LATER_DAY, 'Transitions\_%']
        );
        $expected = [];
        foreach (Records::NUMERICS as $numeric) {
            // the day was archived for the page, although it has no data
            $value = $numeric === Records::DAYS ? 1.0 : 0.0;
            $expected[] = ['name' => Records::getRecordName($idPage, $numeric), 'value' => $value];
        }
        // the website had visits that day
        $expected[] = ['name' => Records::DAYS_WITH_VISITS, 'value' => 1.0];
        usort($expected, fn($a, $b) => strcmp($a['name'], $b['name']));

        self::assertSame($expected, $numerics);
    }

    public function testTheDaysCounterCountsTheDaysWithRecords(): void
    {
        $this->trackEntryFromWebsite('2010-03-05 15:00:00', 'http://a.example/x');
        $idPage = $this->selectPage(self::PAGE_URL);

        $this->archive('week', self::DAY);

        self::assertSame(1.0, $this->getStoredNumeric($idPage, Records::DAYS, 1, '2010-03-05'));
        self::assertSame(1.0, $this->getStoredNumeric($idPage, Records::DAYS, 1, self::DAY));
        // no visits on that day, so nothing was archived
        self::assertNull($this->getStoredNumeric($idPage, Records::DAYS, 1, '2010-03-07'));
        self::assertSame(2.0, $this->getStoredNumeric($idPage, Records::DAYS, 2, '2010-03-01'));
    }

    public function testTheDaysCounterLeavesOutDaysArchivedBeforeThePageWasSelected(): void
    {
        $this->archive('day', self::DAY);
        $idPage = $this->selectPage(self::PAGE_URL);

        $this->archive('month', self::DAY);

        self::assertNull($this->getStoredNumeric($idPage, Records::DAYS, 1, self::DAY));
        self::assertSame(1.0, $this->getStoredNumeric($idPage, Records::DAYS, 1, self::LATER_DAY));
        self::assertSame(1.0, $this->getStoredNumeric($idPage, Records::DAYS, 3, '2010-03-01'));
    }

    public function testAPageNotTrackedYetGetsZeroRecordsUntilItIsTracked(): void
    {
        $earlierDay = '2010-03-08';
        $laterDay = '2010-03-09';
        $pageUrl = 'http://example.org/launched-later.html';
        $this->trackPageview($earlierDay . ' 10:00:00', 'http://example.org/page/one.html');
        $idPage = $this->selectPage($pageUrl);

        $this->archive('day', $earlierDay);
        $this->trackPageview($laterDay . ' 10:00:00', $pageUrl);
        $this->archive('day', $laterDay);

        self::assertSame(1.0, $this->getStoredNumeric($idPage, Records::DAYS, 1, $earlierDay));
        self::assertSame(0.0, $this->getStoredNumeric($idPage, Records::PAGEVIEWS, 1, $earlierDay));
        self::assertSame(1.0, $this->getStoredNumeric($idPage, Records::PAGEVIEWS, 1, $laterDay));
    }

    public function testMonthAndYearEqualTheRawLogQuery(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);

        self::assertSame($this->getRawReport('month', self::DAY), $this->getStoredReport($idPage, 'month', self::DAY));
        self::assertSame($this->getRawReport('year', self::DAY), $this->getStoredReport($idPage, 'year', self::DAY));
        self::assertSame($this->getRawReport('week', self::LATER_DAY), $this->getStoredReport($idPage, 'week', self::LATER_DAY));
    }

    /**
     * @dataProvider getTiedLabelOrders
     *
     * @param list<string> $labels
     */
    public function testOfEqualCountsALongerPeriodKeepsTheLowestLabels(array $labels): void
    {
        $idPage = $this->selectPage('http://example.org/tie.html');
        foreach ($labels as $index => $label) {
            $tracker = Fixture::getTracker(1, Date::factory('2010-03-08')->addDay($index)->toString() . ' 10:00:00', $defaultInit = true);
            $tracker->setUrl('http://example.org/tie.html');
            Fixture::checkResponse($tracker->doTrackPageView('tie'));
            $tracker->setForceVisitDateTime(Date::factory('2010-03-08')->addDay($index)->toString() . ' 10:01:00');
            $tracker->setUrl('http://example.org/tie/' . $label . '.html');
            Fixture::checkResponse($tracker->doTrackPageView($label));
        }
        Config::getInstance()->General['datatable_archiving_maximum_rows_transitions'] = 2;

        $this->archive('week', '2010-03-08');

        $table = Archive::build(1, 'week', '2010-03-08')->getDataTable(Records::getRecordName($idPage, Records::FOLLOWING_PAGES));
        self::assertInstanceOf(DataTable::class, $table);
        // case-insensitive, as the day records' queries order them
        self::assertSame(
            ['example.org/tie/a.html', 'example.org/tie/B.html'],
            array_values(array_map(fn($row) => $row->getColumn('label'), $table->getRowsWithoutSummaryRow()))
        );
        self::assertSame(2, (int) $table->getSummaryRow()->getColumn(Metrics::INDEX_NB_ACTIONS));
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public function getTiedLabelOrders(): array
    {
        return [
            'lowest first' => [['a', 'B', 'C', 'd']],
            'lowest last' => [['d', 'C', 'B', 'a']],
        ];
    }

    public function testRangesAreNotArchived(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);

        // reports sum a range from the records of its subperiods
        $this->archive('range', '2010-03-05,2010-03-14');

        self::assertSame([], $this->getStoredRecordNames(5, '2010-03-05'));
        self::assertNotEmpty(array_intersect($this->getExpectedRecordNames($idPage), $this->getStoredRecordNames(1, self::DAY)));
    }

    public function testArchivesOfSeveralWebsitesHoldNoRecords(): void
    {
        $this->selectPage(self::PAGE_URL);
        // as a roll-up's archives aggregate those of its websites
        $isMultiSite = false;
        Piwik::addAction('ArchiveProcessor.Parameters.getIdSites', function (&$idSites) use (&$isMultiSite): void {
            if ($isMultiSite) {
                $idSites = [1, 2];
            }
        });

        foreach (['day', 'week'] as $period) {
            $params = new Parameters(new Site(1), PeriodFactory::build($period, self::DAY), new Segment('', [1]));
            $archiveProcessor = new ArchiveProcessor($params, new ArchiveWriter($params), new LogAggregator($params));

            $isMultiSite = false;
            self::assertTrue((new PageTransitions())->isEnabled($archiveProcessor), $period);
            $isMultiSite = true;
            self::assertFalse((new PageTransitions())->isEnabled($archiveProcessor), $period);
        }
    }

    public function testListsOfSeveralPagesKeepTheirOwnRowsAndOthers(): void
    {
        Config::getInstance()->General['datatable_archiving_maximum_rows_transitions'] = 1;
        $pageUrls = [self::PAGE_URL, 'http://example.org/the/third_page.html?foo=bar'];
        $raw = [];
        foreach ($pageUrls as $pageUrl) {
            // before archiving, so it comes from the logs
            $raw[$pageUrl] = $this->getRawReport('day', self::DAY, '', $pageUrl, 1);
        }

        $idPages = [];
        foreach ($pageUrls as $pageUrl) {
            $idPages[$pageUrl] = $this->selectPage($pageUrl);
        }

        foreach ($pageUrls as $pageUrl) {
            self::assertSame($raw[$pageUrl], $this->getStoredReport($idPages[$pageUrl], 'day', self::DAY), $pageUrl);
            self::assertArrayHasKey('Others', $raw[$pageUrl]['previousPages'], $pageUrl);
        }
    }

    public function testActionsOfCustomTypesDoNotMixUpPages(): void
    {
        // a plugin's action type above the ones the report uses, next to two pages with consecutive idactions
        $idActionA = $this->insertAction('example.org/custom/a', Action::TYPE_PAGE_URL);
        $idActionB = $this->insertAction('example.org/custom/b', Action::TYPE_PAGE_URL);
        $idActionCustom = $this->insertAction('custom-17', 17);
        self::assertSame($idActionA + 1, $idActionB);
        $idActionOne = StaticContainer::get(Service::class)->getIdActionForUrl(self::PAGE_URL);
        $this->insertActionAfter($idActionOne, $idActionA);
        $this->insertActionAfter($idActionA, $idActionCustom);
        $this->insertActionAfter($idActionA, $idActionB);

        $pageUrls = ['http://example.org/custom/a', 'http://example.org/custom/b'];
        $raw = [];
        foreach ($pageUrls as $pageUrl) {
            $raw[$pageUrl] = $this->getRawReport('day', self::DAY, '', $pageUrl);
        }
        $idPageA = $this->selectPage($pageUrls[0]);
        $idPageB = $this->selectPage($pageUrls[1]);
        self::assertSame([$idPageB => $idActionB, $idPageA => $idActionA], StaticContainer::get(Service::class)->getIdActionsByPage(1));

        self::assertSame($raw[$pageUrls[0]], $this->getStoredReport($idPageA, 'day', self::DAY));
        self::assertSame($raw[$pageUrls[1]], $this->getStoredReport($idPageB, 'day', self::DAY));
        self::assertSame([], $raw[$pageUrls[1]]['followingPages']);
    }

    public function testLongerPeriodsAreSummedFromTheStoredDays(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);
        $firstDay = $this->getStoredReport($idPage, 'day', self::DAY);
        $laterDay = $this->getStoredReport($idPage, 'day', self::LATER_DAY);

        // only the stored days can account for this
        Db::query(
            'UPDATE ' . Common::prefixTable('archive_numeric_2010_03') . ' SET value = value + 1000 WHERE period = 1 AND date1 = ? AND name = ?',
            [self::DAY, Records::getRecordName($idPage, Records::PAGEVIEWS)]
        );

        $month = $this->getStoredReport($idPage, 'month', self::DAY);

        self::assertSame($firstDay['pageMetrics']['pageviews'] + $laterDay['pageMetrics']['pageviews'] + 1000, $month['pageMetrics']['pageviews']);
        foreach (['loops', 'entries', 'exits'] as $metric) {
            self::assertSame($firstDay['pageMetrics'][$metric] + $laterDay['pageMetrics'][$metric], $month['pageMetrics'][$metric]);
        }
        foreach (Records::ACTION_LISTS as $list) {
            self::assertSame($this->sumCounts($firstDay[$list], $laterDay[$list]), $month[$list], $list);
        }
    }

    public function testListsKeepTheConfiguredNumberOfRowsPlusOthers(): void
    {
        Config::getInstance()->General['datatable_archiving_maximum_rows_transitions'] = 1;
        $this->trackEntryFromWebsite(self::DAY . ' 15:00:00', 'http://a.example/x');
        $this->trackEntryFromWebsite(self::DAY . ' 16:00:00', 'http://b.example/y');
        $this->trackEntryFromWebsite(self::LATER_DAY . ' 15:00:00', 'http://a.example/x');
        $idPage = $this->selectPage(self::PAGE_URL);
        $raw = ['day' => $this->getRawReport('day', self::DAY), 'month' => $this->getRawReport('month', self::DAY)];

        foreach (['day' => 1, 'month' => 1] as $period => $maxRows) {
            $this->archive($period, self::DAY);
            $archive = Archive::build(1, $period, self::DAY);

            $previousPages = $archive->getDataTable(Records::getRecordName($idPage, Records::PREVIOUS_PAGES));
            $this->assertTruncatedAt($maxRows, $raw[$period]['previousPages'], $previousPages, Metrics::INDEX_NB_ACTIONS, $period);

            $referrers = $archive->getDataTableExpanded(Records::getRecordName($idPage, Records::REFERRERS));
            $websites = $referrers->getRowFromLabel(Common::REFERRER_TYPE_WEBSITE)->getSubtable();
            $this->assertTruncatedAt($maxRows, $raw[$period]['referrers']['website']['details'], $websites, Metrics::INDEX_NB_VISITS, $period);
        }
    }

    /**
     * @param array<string, int> $rawCounts every row of the raw report
     */
    private function assertTruncatedAt(int $maxRows, array $rawCounts, DataTable $table, int $column, string $period): void
    {
        self::assertGreaterThan($maxRows, count($rawCounts), $period);
        rsort($rawCounts);
        $topCounts = array_slice($rawCounts, 0, $maxRows);

        $storedCounts = [];
        foreach ($table->getRowsWithoutSummaryRow() as $row) {
            $storedCounts[] = (int) $row->getColumn($column);
        }
        rsort($storedCounts);

        self::assertSame($topCounts, $storedCounts, $period);
        self::assertSame(array_sum($rawCounts) - array_sum($topCounts), (int) $table->getSummaryRow()->getColumn($column), $period);
    }

    public function testNoRecordsForAPreProcessedSegmentWhoseTransitionsArchivingIsDisabled(): void
    {
        $this->selectPage(self::PAGE_URL);
        Config::getInstance()->General['disable_archiving_segment_for_plugins'] = 'Transitions';
        $segment = new Segment(self::SEGMENT, [1]);

        // the segment's archive for all plugins, whose Transitions records would never be served
        $this->preProcessSegment(self::SEGMENT);
        Cache::getTransientCache()->flushAll();
        self::assertGreaterThan(0, Archive::build(1, 'day', self::DAY, self::SEGMENT)->getNumeric('nb_visits'));

        self::assertGreaterThan(0, (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . Common::prefixTable('archive_numeric_2010_03') . ' WHERE idsite = 1 AND period = 1 AND date1 = ? AND name = ?',
            [self::DAY, Rules::getDoneFlagArchiveContainsAllPlugins($segment)]
        ));
        self::assertSame(0, (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . Common::prefixTable('archive_numeric_2010_03') . ' r JOIN ' . Common::prefixTable('archive_numeric_2010_03')
            . ' f ON f.idarchive = r.idarchive AND f.name LIKE ? WHERE r.name LIKE ?',
            [Rules::getDoneFlagArchiveContainsAllPlugins($segment) . '%', 'Transitions\_%']
        ));
    }

    public function testNoRecordsForASegmentThatIsNotPreProcessed(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);
        $segment = new Segment(self::SEGMENT, [1]);

        // the segment's Transitions archive, archived in a request
        Cache::getTransientCache()->flushAll();
        Archive::build(1, 'day', self::DAY, self::SEGMENT)->getNumeric(Records::getRebuildReportName($idPage));

        self::assertSame(1, (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . Common::prefixTable('archive_numeric_2010_03') . ' WHERE idsite = 1 AND period = 1 AND date1 = ? AND name = ?',
            [self::DAY, Rules::getDoneFlagArchiveContainsOnePlugin($segment, 'Transitions')]
        ));
        self::assertSame(0, (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . Common::prefixTable('archive_numeric_2010_03') . " WHERE name LIKE 'Transitions\\_%'"
        ));
    }

    /**
     * @dataProvider getSegments
     */
    public function testARebuildRequestBuildsOnlyTheRequestedPage(string $segment): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);
        $otherIdPage = $this->selectPage(self::OTHER_PAGE_URL);
        $this->archive('day', self::DAY, $segment);

        // as core:archive runs a scheduled rebuild
        $_GET['trigger'] = 'archivephp';
        $_GET['pluginOnly'] = '1';
        $_GET['requestedReport'] = Records::getRebuildReportName($idPage);
        foreach (['day', 'week'] as $period) {
            $params = new Parameters(new Site(1), PeriodFactory::build($period, self::DAY), new Segment($segment, [1]));
            $params->setRequestedPlugin('Transitions');
            $params->setArchiveOnlyReport(Records::getRebuildReportName($idPage));
            (new Loader($params))->prepareArchive('Transitions');
        }

        $doneFlag = Rules::getDoneFlagArchiveContainsOnePlugin(new Segment($segment, [1]), 'Transitions');
        $periodIds = ['day' => 1, 'week' => 2];
        $dates = ['day' => self::DAY, 'week' => '2010-03-01'];
        foreach ($periodIds as $period => $periodId) {
            $idArchive = (int) Db::fetchOne(
                'SELECT idarchive FROM ' . Common::prefixTable('archive_numeric_2010_03')
                . ' WHERE idsite = 1 AND period = ? AND date1 = ? AND name = ? AND value = ?',
                [$periodId, $dates[$period], $doneFlag, ArchiveWriter::DONE_PARTIAL]
            );
            self::assertGreaterThan(0, $idArchive, $period);
            self::assertSame($this->getExpectedRecordNames($idPage), $this->getStoredRecordNames($periodId, $dates[$period], $idArchive), $period);
        }

        self::assertNotEmpty(array_intersect($this->getExpectedRecordNames($otherIdPage), $this->getStoredRecordNames(1, self::DAY)));
        self::assertEmpty(array_intersect($this->getExpectedRecordNames($otherIdPage), $this->getStoredRecordNames(2, '2010-03-01')));
        self::assertSame(1.0, $this->getStoredNumeric($idPage, Records::DAYS, 2, '2010-03-01'));
    }

    /**
     * @return array<string, array{string}>
     */
    public function getSegments(): array
    {
        return ['all visits' => [''], 'segment' => [self::SEGMENT]];
    }

    public function testLongerPeriodsOfASegmentEqualTheRawLogQuery(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);

        self::assertSame($this->getRawReport('month', self::DAY, self::SEGMENT), $this->getStoredReport($idPage, 'month', self::DAY, self::SEGMENT));
        self::assertSame($this->getRawReport('week', self::DAY, self::SEGMENT), $this->getStoredReport($idPage, 'week', self::DAY, self::SEGMENT));
    }

    public function testAnInvalidRowLimitOnlySkipsTheTransitionsRecords(): void
    {
        $this->selectPage(self::PAGE_URL);
        Config::getInstance()->General['datatable_archiving_maximum_rows_transitions'] = 0;

        Cache::getTransientCache()->flushAll();
        $archive = Archive::build(1, 'day', self::DAY);
        $visits = $archive->getNumeric('nb_visits');
        $archive->getDataTable('Actions_actions_url');

        self::assertGreaterThan(0, $visits);
        self::assertSame([], $this->getStoredRecordNames(1, self::DAY));
        self::assertGreaterThan(0, (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . Common::prefixTable('archive_blob_2010_03') . ' WHERE idsite = 1 AND period = 1 AND date1 = ? AND name = ?',
            [self::DAY, 'Actions_actions_url']
        ));
    }

    public function testARemovedPageIsNoLongerArchived(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);
        $otherIdPage = $this->selectPage(self::OTHER_PAGE_URL);
        StaticContainer::get(Service::class)->removePage(1, $otherIdPage);
        // before the day
        Db::query('UPDATE ' . Common::prefixTable('transitions_preprocessed_page') . " SET removed_date = '2010-03-05 23:59:59' WHERE idpage = ?", [$otherIdPage]);

        $this->archive('day', self::DAY);

        self::assertSame($this->getExpectedRecordNames($idPage), $this->getStoredRecordNames(1, self::DAY));
        self::assertNotSame($idPage, $otherIdPage);
    }

    public function testArchivingALongerPeriodAgainKeepsTheRecordsOfAPageRemovedSince(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);
        $month = $this->getStoredReport($idPage, 'month', self::DAY);
        StaticContainer::get(Service::class)->removePage(1, $idPage);

        StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([1], [Date::factory(self::DAY)], 'month');
        $this->archive('month', self::DAY);

        self::assertSame($this->getExpectedRecordNames($idPage), $this->getStoredRecordNames(3, '2010-03-01', $this->getLatestIdArchive(3, '2010-03-01')));
        self::assertSame($month, $this->getStoredReport($idPage, 'month', self::DAY));

        $served = API::getInstance()->getTransitionsForAction(self::PAGE_URL, 'url', 1, 'month', self::DAY);
        self::assertSame(1, $served['preprocessed']);
        self::assertSame($month['pageMetrics'], array_map('intval', $served['pageMetrics']));

        // a period that started after the removal is archived without it
        Db::query('UPDATE ' . Common::prefixTable('transitions_preprocessed_page') . " SET removed_date = '2010-03-07 00:00:00'");
        StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([1], [Date::factory(self::LATER_DAY)], 'week');
        $this->archive('week', self::LATER_DAY);
        self::assertSame([], $this->getStoredRecordNames(2, '2010-03-08', $this->getLatestIdArchive(2, '2010-03-08')));
    }

    public function testArchivingALongerPeriodAgainBuildsOnlyTheRemovedPagesWhoseSubperiodsHoldTheirRecords(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);
        $this->archive('month', self::DAY);
        // selected and removed while nothing was archived
        $otherIdPage = $this->selectPage(self::OTHER_PAGE_URL);
        StaticContainer::get(Service::class)->removePage(1, $otherIdPage);
        StaticContainer::get(Service::class)->removePage(1, $idPage);

        StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([1], [Date::factory(self::DAY)], 'month');
        $this->archive('month', self::DAY);

        self::assertSame($this->getExpectedRecordNames($idPage), $this->getStoredRecordNames(3, '2010-03-01', $this->getLatestIdArchive(3, '2010-03-01')));
    }

    public function testArchivingADayAgainKeepsTheRecordsOfAPageRemovedSince(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);
        $month = $this->getStoredReport($idPage, 'month', self::DAY);
        $day = $this->getStoredReport($idPage, 'day', self::DAY);
        StaticContainer::get(Service::class)->removePage(1, $idPage);

        // for example after late tracking or the deletion of another page's visits; the month is invalidated with it
        StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([1], [Date::factory(self::DAY)], 'day');
        $this->archive('month', self::DAY);

        self::assertSame($this->getExpectedRecordNames($idPage), $this->getStoredRecordNames(1, self::DAY, $this->getLatestIdArchive(1, self::DAY)));
        self::assertSame($day, $this->getStoredReport($idPage, 'day', self::DAY));

        foreach (['day' => $day, 'month' => $month] as $period => $stored) {
            $served = API::getInstance()->getTransitionsForAction(self::PAGE_URL, 'url', 1, $period, self::DAY);
            self::assertSame(1, $served['preprocessed'], $period);
            self::assertSame($stored['pageMetrics'], array_map('intval', $served['pageMetrics']), $period);
        }
    }

    public function testArchivingADayAgainBuildsOnlyTheRemovedPagesWhoseRecordsItHolds(): void
    {
        $idPage = $this->selectPage(self::PAGE_URL);
        $this->archive('day', self::DAY);
        // selected and removed while the day wasn't archived
        $otherIdPage = $this->selectPage(self::OTHER_PAGE_URL);
        StaticContainer::get(Service::class)->removePage(1, $otherIdPage);
        StaticContainer::get(Service::class)->removePage(1, $idPage);

        StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([1], [Date::factory(self::DAY)], 'day');
        $this->archive('day', self::DAY);

        self::assertSame($this->getExpectedRecordNames($idPage), $this->getStoredRecordNames(1, self::DAY, $this->getLatestIdArchive(1, self::DAY)));
    }

    public function testARemovedPageWhoseRecordsOfADayAreInAPartialArchiveOnlyIsBuiltWhenTheDayIsArchivedAgain(): void
    {
        // archived before the page was selected, so the page's records are in the partial archive of its rebuild
        $this->archive('day', self::DAY);
        $idPage = $this->selectPage(self::PAGE_URL);
        $this->rebuild($idPage, 'day', self::DAY);
        StaticContainer::get(Service::class)->removePage(1, $idPage);
        $stored = $this->getStoredNumeric($idPage, Records::PAGEVIEWS, 1, self::DAY);
        self::assertGreaterThan(0, $stored);

        // late data, for example
        StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([1], [Date::factory(self::DAY)], 'day');
        $this->archive('day', self::DAY);

        $idArchive = $this->getLatestIdArchive(1, self::DAY);
        self::assertSame($this->getExpectedRecordNames($idPage), $this->getStoredRecordNames(1, self::DAY, $idArchive));
        self::assertSame($stored, (float) Db::fetchOne(
            'SELECT value FROM ' . Common::prefixTable('archive_numeric_2010_03') . ' WHERE idarchive = ? AND name = ?',
            [$idArchive, Records::getRecordName($idPage, Records::PAGEVIEWS)]
        ));
    }

    /**
     * Archives the page alone, as `core:archive` runs the rebuild scheduled when it is selected.
     */
    private function rebuild(int $idPage, string $period, string $date): void
    {
        $_GET['trigger'] = 'archivephp';
        $_GET['pluginOnly'] = '1';
        $_GET['requestedReport'] = Records::getRebuildReportName($idPage);
        try {
            $params = new Parameters(new Site(1), PeriodFactory::build($period, $date), new Segment('', [1]));
            $params->setRequestedPlugin('Transitions');
            $params->setArchiveOnlyReport(Records::getRebuildReportName($idPage));
            (new Loader($params))->prepareArchive('Transitions');
        } finally {
            unset($_GET['trigger'], $_GET['pluginOnly'], $_GET['requestedReport']);
        }
    }

    private function getLatestIdArchive(int $periodId, string $date1): int
    {
        return (int) Db::fetchOne(
            'SELECT MAX(idarchive) FROM ' . Common::prefixTable('archive_numeric_2010_03') . " WHERE idsite = 1 AND period = ? AND date1 = ? AND name = 'done'",
            [$periodId, $date1]
        );
    }

    private function insertAction(string $name, int $type): int
    {
        Db::query(
            'INSERT INTO ' . Common::prefixTable('log_action') . ' (name, hash, type, url_prefix) VALUES (?, CRC32(?), ?, NULL)',
            [$name, $name, $type]
        );

        return (int) Db::get()->lastInsertId();
    }

    /**
     * Adds an action to a visit of the fixture's first day, following the given action.
     */
    private function insertActionAfter(int $idActionRef, int $idPage): void
    {
        Db::query(
            'INSERT INTO ' . Common::prefixTable('log_link_visit_action')
            . ' (idsite, idvisitor, idvisit, idaction_url_ref, idaction_name_ref, server_time, idaction_url, idaction_name)'
            . ' SELECT idsite, idvisitor, idvisit, ?, NULL, server_time, ?, NULL FROM ' . Common::prefixTable('log_link_visit_action')
            . ' WHERE idsite = 1 AND server_time >= ? AND server_time < ? ORDER BY idlink_va LIMIT 1',
            [$idActionRef, $idPage, self::DAY . ' 00:00:00', self::DAY . ' 23:59:59']
        );
    }

    private function trackPageview(string $dateTime, string $url): void
    {
        $tracker = Fixture::getTracker(1, $dateTime, $defaultInit = true);
        $tracker->setUrl($url);
        Fixture::checkResponse($tracker->doTrackPageView('title'));
    }

    private function trackEntryFromWebsite(string $dateTime, string $referrerUrl): void
    {
        $tracker = Fixture::getTracker(1, $dateTime, $defaultInit = true);
        $tracker->setUrlReferrer($referrerUrl);
        $tracker->setUrl(self::PAGE_URL);
        Fixture::checkResponse($tracker->doTrackPageView('page title - page/one.html'));
    }

    private function selectPage(string $url): int
    {
        return API::getInstance()->addPreprocessedPage(1, $url)['idpage'];
    }

    private function archive(string $period, string $date, string $segment = ''): void
    {
        if ($segment !== '') {
            $this->preProcessSegment($segment);
        }
        Cache::getTransientCache()->flushAll();
        // reading any record of the plugin archives it
        Archive::build(1, $period, $date, $segment)->getNumeric(Records::getRebuildReportName(1));
    }

    /**
     * Records are built for pre-processed segments only.
     */
    private function preProcessSegment(string $segment): void
    {
        foreach (SegmentEditorAPI::getInstance()->getAll(1) as $stored) {
            if ($stored['definition'] === $segment) {
                return;
            }
        }

        // a segment can only be pre-processed with cron archiving
        $general = Config::getInstance()->General;
        Config::getInstance()->General['enable_browser_archiving_triggering'] = 0;
        try {
            SegmentEditorAPI::getInstance()->add('pre-processed', $segment, 1, true);
        } finally {
            Config::getInstance()->General = $general;
        }
        Cache::getTransientCache()->flushAll();
        Cache::getEagerCache()->flushAll();
    }

    private function getStoredNumeric(int $idPage, string $numeric, int $periodId, string $date1): ?float
    {
        $value = Db::fetchOne(
            'SELECT value FROM ' . ArchiveTableCreator::getNumericTable(Date::factory($date1), false)
            . ' WHERE idsite = 1 AND period = ? AND date1 = ? AND name = ? ORDER BY ts_archived DESC',
            [$periodId, $date1, Records::getRecordName($idPage, $numeric)]
        );

        return $value === false ? null : (float) $value;
    }

    /**
     * @return list<string>
     */
    private function getExpectedRecordNames(int $idPage): array
    {
        $names = [];
        foreach (array_merge(Records::ACTION_LISTS, [Records::REFERRERS], Records::NUMERICS) as $part) {
            $names[] = Records::getRecordName($idPage, $part);
        }
        sort($names);

        return $names;
    }

    /**
     * Names of the page records stored for the period, leaving out subtable chunks.
     *
     * @return list<string>
     */
    private function getStoredRecordNames(int $periodId, string $date1, ?int $idArchive = null): array
    {
        $names = [];
        foreach (['archive_numeric_2010_03', 'archive_blob_2010_03'] as $table) {
            $sql = 'SELECT DISTINCT name FROM ' . Common::prefixTable($table) . ' WHERE idsite = 1 AND period = ? AND date1 = ? AND name LIKE ?';
            $bind = [$periodId, $date1, 'Transitions\_%'];
            if ($idArchive !== null) {
                $sql .= ' AND idarchive = ?';
                $bind[] = $idArchive;
            }
            foreach (Db::fetchAll($sql, $bind) as $row) {
                if (Records::getIdPageOfRecord($row['name']) !== null) {
                    $names[] = $row['name'];
                }
            }
        }
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    /**
     * The stored records of the page, in the shape of {@link getRawReport()}.
     *
     * @return array<string, mixed>
     */
    private function getStoredReport(int $idPage, string $period, string $date, string $segment = ''): array
    {
        $this->archive($period, $date, $segment);
        $archive = Archive::build(1, $period, $date, $segment);

        $numericNames = [];
        foreach (Records::NUMERICS as $numeric) {
            $numericNames[$numeric] = Records::getRecordName($idPage, $numeric);
        }
        $numerics = $archive->getNumeric(array_values($numericNames));

        $report = ['pageMetrics' => []];
        foreach (['loops', 'pageviews', 'entries', 'exits'] as $metric) {
            // entries are counted from the referrers below, as the report does
            $report['pageMetrics'][$metric] = $metric === 'entries' ? 0 : (int) $numerics[$numericNames[$metric]];
        }
        foreach (Records::ACTION_LISTS as $list) {
            $report[$list] = $this->getCounts($archive->getDataTable(Records::getRecordName($idPage, $list)), Metrics::INDEX_NB_ACTIONS);
        }

        $report['referrers'] = [];
        $referrers = $archive->getDataTableExpanded(Records::getRecordName($idPage, Records::REFERRERS));
        foreach ($referrers->getRows() as $row) {
            $subtable = $row->getSubtable();
            $details = $subtable ? $this->getCounts($subtable, Metrics::INDEX_NB_VISITS) : [];
            if (isset($details[Records::UNKNOWN_SEARCH_ENGINE_LABEL])) {
                $details[Piwik::translate('General_Unknown')] = $details[Records::UNKNOWN_SEARCH_ENGINE_LABEL];
                unset($details[Records::UNKNOWN_SEARCH_ENGINE_LABEL]);
            }
            ksort($details);

            $report['referrers'][\Piwik\Plugins\Referrers\getReferrerTypeFromShortName($row->getColumn('label'))] = [
                'visits' => (int) $row->getColumn(Metrics::INDEX_NB_VISITS),
                'details' => $details,
            ];
        }
        ksort($report['referrers']);
        $report['pageMetrics']['entries'] = array_sum(array_column($report['referrers'], 'visits'));

        return $report;
    }

    /**
     * The raw-log report, as label => count. By default with a row limit above the stored one, so the logs are queried,
     * and every row of the fixture.
     *
     * @return array<string, mixed>
     */
    private function getRawReport(string $period, string $date, string $segment = '', string $pageUrl = self::PAGE_URL, ?int $limit = null): array
    {
        $raw = API::getInstance()->getTransitionsForAction($pageUrl, 'url', 1, $period, $date, $segment, $limit ?? Records::getMaxRows(1) + 1);
        self::assertArrayNotHasKey('preprocessed', $raw);

        $report = ['pageMetrics' => array_map('intval', $raw['pageMetrics'])];
        foreach (Records::ACTION_LISTS as $list) {
            $report[$list] = $this->getCounts($raw[$list], 'referrals');
        }

        $report['referrers'] = [];
        foreach ($raw['referrers'] as $referrer) {
            if (empty($referrer['visits'])) {
                // the placeholder row of a page without entries
                continue;
            }

            $details = [];
            foreach ($referrer['details'] ?? [] as $detail) {
                $details[$detail['label']] = (int) $detail['referrals'];
            }
            ksort($details);
            $report['referrers'][$referrer['shortName']] = ['visits' => (int) $referrer['visits'], 'details' => $details];
        }
        ksort($report['referrers']);

        return $report;
    }

    /**
     * @return array<string, int> count by label, the summary row as `Others`
     */
    private function getCounts(DataTable $table, $column): array
    {
        $counts = [];
        foreach ($table->getRows() as $row) {
            $label = $row->isSummaryRow() ? 'Others' : (string) $row->getColumn('label');
            $counts[$label] = (int) $row->getColumn($column);
        }
        ksort($counts);

        return $counts;
    }

    /**
     * @param array<string, int> $counts
     * @param array<string, int> $otherCounts
     * @return array<string, int>
     */
    private function sumCounts(array $counts, array $otherCounts): array
    {
        foreach ($otherCounts as $label => $count) {
            $counts[$label] = ($counts[$label] ?? 0) + $count;
        }
        ksort($counts);

        return $counts;
    }
}

PreprocessedPagesArchivingTest::$fixture = new SomeVisitsManyPageviewsWithTransitions();
