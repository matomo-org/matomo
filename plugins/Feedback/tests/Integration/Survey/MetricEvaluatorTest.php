<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Integration\Survey;

use Piwik\Archive\ArchiveInvalidator;
use Piwik\Common;
use Piwik\Concurrency\Lock;
use Piwik\Concurrency\LockBackend;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\CronArchive;
use Piwik\Date;
use Piwik\Db;
use Piwik\DataAccess\ArchiveTableCreator;
use Piwik\Piwik;
use Piwik\Log\LoggerInterface;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Plugins\Feedback\Survey\CampaignStore;
use Piwik\Plugins\Feedback\Survey\MetricEvaluator;
use Piwik\Plugins\Feedback\Survey\MetricResults;
use Piwik\Plugins\Feedback\Survey\MetricRule;
use Piwik\Option;
use Piwik\API\Request;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Cache;

/**
 * Evaluates metric rules against data that was tracked and archived for real.
 *
 * Website 1 has 3 visits of 2 page views each on 2026-11-02, website 2 has 2 visits of one page
 * view on 2026-11-03, and website 1 one visit on 2025-06-01. These days, and the periods containing
 * them, are archived. Website 1 also has one visit on 2026-11-10 that was tracked after archiving,
 * so it has logs but no archive.
 *
 * @group Feedback
 * @group Survey
 */
class MetricEvaluatorTest extends IntegrationTestCase
{
    private CampaignStore $store;
    private MetricResults $results;

    private int $outboundRequests = 0;

    /**
     * @var array<string, mixed>
     */
    private array $originalGeneral;

    public static function beforeTableDataCached(): void
    {
        parent::beforeTableDataCached();

        Fixture::createSuperUser(true);
        $idSite1 = Fixture::createWebsite('2026-01-01 00:00:00');
        $idSite2 = Fixture::createWebsite('2026-01-01 00:00:00');

        $general = Config::getInstance()->General;
        $general['enable_browser_archiving_triggering'] = 0;
        $general['browser_archiving_disabled_enforce'] = 1;
        Config::getInstance()->General = $general;
        Cache::deleteTrackerCache();

        for ($visit = 0; $visit < 3; $visit++) {
            self::trackVisit($idSite1, '2026-11-02 1' . $visit . ':00:00', 2);
        }
        for ($visit = 0; $visit < 2; $visit++) {
            self::trackVisit($idSite2, '2026-11-03 1' . $visit . ':00:00', 1);
        }
        self::trackVisit($idSite1, '2025-06-01 10:00:00', 1);

        (new CronArchive())->main();

        self::trackVisit($idSite1, '2026-11-10 10:00:00', 1);
    }

    public function setUp(): void
    {
        parent::setUp();

        $this->originalGeneral = Config::getInstance()->General;
        $general = $this->originalGeneral;
        $general['enable_internet_features'] = 1;
        Config::getInstance()->General = $general;
        // shows that evaluating starts no archiving even where browsers may trigger it
        $this->setBrowserArchiving(true);

        Piwik::addAction('Http.sendHttpRequest', function () {
            $this->outboundRequests++;
        });

        $this->store = StaticContainer::get(CampaignStore::class);
        $this->results = StaticContainer::get(MetricResults::class);
        FakeAccess::clearAccess(true);
    }

    public function tearDown(): void
    {
        Config::getInstance()->General = $this->originalGeneral;

        parent::tearDown();
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
        ];
    }

    public function testTotalsAddUpEveryWebsiteAndPeriod(): void
    {
        $this->evaluate([
            'visits-at-min' => [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 5)],
            'visits-above-total' => [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 6)],
            'pageviews-at-min' => [$this->rule('nb_pageviews', 'day', '2026-11-02,2026-11-03', 8)],
            'pageviews-above-total' => [$this->rule('nb_pageviews', 'day', '2026-11-02,2026-11-03', 8.1)],
            'actions-week' => [$this->rule('nb_actions', 'week', '2026-11-02', 8)],
            'visits-month' => [$this->rule('nb_visits', 'month', '2026-11-01', 5)],
            'both' => [
                $this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 5),
                $this->rule('nb_actions', 'week', '2026-11-02', 9),
            ],
        ]);

        $this->assertResults([
            'visits-at-min' => true,
            'visits-above-total' => false,
            'pageviews-at-min' => true,
            'pageviews-above-total' => false,
            'actions-week' => true,
            'visits-month' => true,
            'both' => false,
        ]);
    }

    /**
     * @dataProvider getUsersWithoutAccessToEveryWebsite
     */
    public function testTotalsCoverEveryWebsiteWhateverTheUsersAccess(string $login, array $idSitesView): void
    {
        FakeAccess::clearAccess(false, [], $idSitesView, $login);

        $this->evaluate(['both-websites' => [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 5)]]);

        $this->assertResults(['both-websites' => true]);
        $this->assertFalse(Piwik::hasUserSuperUserAccess());
        $this->assertSame($login, Piwik::getCurrentUserLogin());
    }

    public function getUsersWithoutAccessToEveryWebsite(): iterable
    {
        yield 'anonymous' => ['anonymous', []];
        yield 'viewer of one website' => ['viewer', [1]];
    }

    public function testADatabaseErrorLeavesTheEvaluationUnfinished(): void
    {
        FakeAccess::clearAccess(false, [], [1], 'viewer');
        Piwik::addAction('Archive.noArchivedData', function () {
            throw new \Zend_Db_Statement_Exception('Lock wait timeout exceeded');
        });

        // a day without visits has no archive
        $this->evaluate(['a' => [$this->rule('nb_visits', 'day', '2026-11-10', 0)]]);

        $this->assertFalse(Piwik::hasUserSuperUserAccess());
        $this->assertSame('viewer', Piwik::getCurrentUserLogin());
        $this->assertResults(['a' => null]);
        Date::$now = Date::getNowTimestamp() + MetricResults::RETRY_AFTER_SECONDS;
        try {
            $this->assertTrue($this->results->needsEvaluation());
        } finally {
            Date::$now = null;
        }
    }

    public function testAnEvaluationThatLosesItsLockStopsReadingAndSavesNothing(): void
    {
        $backend = StaticContainer::get(LockBackend::class);
        $otherProcess = new Lock($backend, 'FeedbackSurveyMetricEvaluation');
        $queries = 0;
        Piwik::addAction('Archive.noArchivedData', function () use ($backend, $otherProcess, &$queries) {
            if (1 === ++$queries) {
                $backend->deleteIfKeyHasValue('FeedbackSurveyMetricEvaluation', $backend->get('FeedbackSurveyMetricEvaluation'));
                $otherProcess->acquireLock('', 60);
            }
        });

        try {
            // a day without visits has no archive, so the query for each website reports it
            $this->evaluate([
                'a' => [$this->rule('nb_visits', 'day', '2026-11-10', 0)],
                'b' => [$this->rule('nb_visits', 'day', '2026-11-11', 0)],
            ], OneWebsitePerQueryMetricEvaluator::class);

            $this->assertSame(1, $queries);
            $this->assertResults(['a' => null, 'b' => null]);
            $this->assertTrue($otherProcess->isLocked());
        } finally {
            $otherProcess->unlock();
        }
    }

    public function testAnEvaluationOutOfTimeReadsNoFurtherTotalAndFinishes(): void
    {
        Date::$now = Date::getNowTimestamp();
        $queries = 0;
        Piwik::addAction('Archive.noArchivedData', function () use (&$queries) {
            $queries++;
            // the whole time budget
            Date::$now += 300;
        });

        try {
            // a day without visits has no archive, so the query for each website reports it
            $this->evaluate([
                'a' => [$this->rule('nb_visits', 'day', '2026-11-10', 0)],
                'b' => [$this->rule('nb_visits', 'day', '2026-11-11', 0)],
            ], OneWebsitePerQueryMetricEvaluator::class);

            $this->assertSame(1, $queries);
            $this->assertResults(['a' => false, 'b' => false]);
            $this->assertFalse($this->results->needsEvaluation());
        } finally {
            Date::$now = null;
        }
    }

    public function testATotalWhoseLastQueryOutlastsTheTimeBudgetIsKept(): void
    {
        Date::$now = Date::getNowTimestamp();
        $queries = 0;
        // website 2, read last, has no archive of 2026-11-02
        Piwik::addAction('Archive.noArchivedData', function () use (&$queries) {
            $queries++;
            Date::$now += 300;
        });

        try {
            $this->evaluate(['a' => [$this->rule('nb_visits', 'day', '2026-11-02', 3)]], OneWebsitePerQueryMetricEvaluator::class);

            $this->assertSame(1, $queries);
            $this->assertResults(['a' => true]);
        } finally {
            Date::$now = null;
        }
    }

    public function testARuleOnADeactivatedPluginFailsOnlyItsOwnCampaign(): void
    {
        $pluginsToLoad = new \ReflectionProperty(PluginManager::class, 'pluginsToLoad');
        $pluginsToLoad->setAccessible(true);
        $activated = $pluginsToLoad->getValue(PluginManager::getInstance());
        $pluginsToLoad->setValue(PluginManager::getInstance(), array_values(array_diff($activated, ['Goals'])));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with($this->anything(), $this->callback(function (array $context): bool {
            return 1 === $context['count'] && 'reading it failed' === $context['reasons'];
        }));

        try {
            $this->evaluate([
                'conversions' => [$this->rule('nb_conversions', 'day', '2026-11-02', 0)],
                'visits' => [$this->rule('nb_visits', 'day', '2026-11-02', 3)],
            ], MetricEvaluator::class, $logger);
        } finally {
            $pluginsToLoad->setValue(PluginManager::getInstance(), $activated);
        }

        $this->assertResults(['conversions' => false, 'visits' => true]);
    }

    public function testAnHourlyEvaluationFinishedMeanwhileElsewhereIsNotRepeated(): void
    {
        $this->evaluate(['a' => [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 5)]]);
        $refreshedAt = (int) $this->store->getRefreshedAt();
        $this->results->start($refreshedAt);
        Date::$now = Date::getNowTimestamp() + MetricResults::RETRY_AFTER_SECONDS;

        try {
            $this->assertTrue($this->results->needsEvaluation());
            // another process finishes behind this one's option cache, with results this one would not get
            Db::query('UPDATE `' . Common::prefixTable('option') . '` SET option_value = ? WHERE option_name = ?', [
                json_encode(['refreshedAt' => $refreshedAt, 'results' => ['a' => false]]),
                'Feedback.surveyCampaignMetricResults',
            ]);

            StaticContainer::get(MetricEvaluator::class)->evaluate(true);

            $this->results->clearCache();
            $this->assertResults(['a' => false]);
        } finally {
            Date::$now = null;
        }
    }

    public function testTotalsAreTheSameWhenReadOneWebsiteAtATime(): void
    {
        $this->evaluate([
            'visits-at-min' => [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 5)],
            'visits-above-total' => [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 6)],
        ], OneWebsitePerQueryMetricEvaluator::class);

        $this->assertResults(['visits-at-min' => true, 'visits-above-total' => false]);
    }

    public function testARollUpIsNotCountedOnTopOfItsWebsites(): void
    {
        // a roll-up's archive already adds up its websites, so its own visits must be left out
        Db::query('UPDATE ' . Common::prefixTable('site') . " SET type = 'rollup' WHERE idsite = 2");
        try {
            $this->evaluate([
                'without-the-roll-up' => [$this->rule('nb_visits', 'week', '2026-11-02', 3)],
                'with-the-roll-up' => [$this->rule('nb_visits', 'week', '2026-11-02', 4)],
            ]);
        } finally {
            Db::query('UPDATE ' . Common::prefixTable('site') . " SET type = 'website' WHERE idsite = 2");
        }

        $this->assertResults(['without-the-roll-up' => true, 'with-the-roll-up' => false]);
    }

    public function testAWebsiteWithoutVisitsInAPeriodAddsNothing(): void
    {
        // website 2 has no archive for 2026-11-02, website 1 none for 2026-11-03
        $this->evaluate([
            'first-day' => [$this->rule('nb_visits', 'day', '2026-11-02', 3)],
            'second-day' => [$this->rule('nb_visits', 'day', '2026-11-03', 2)],
            'second-day-above' => [$this->rule('nb_visits', 'day', '2026-11-03', 3)],
        ]);

        $this->assertResults(['first-day' => true, 'second-day' => true, 'second-day-above' => false]);
    }

    public function testARuleWithoutAnyArchivedPeriodNeverMatches(): void
    {
        $this->evaluate([
            'day-without-archive' => [$this->rule('nb_visits', 'day', '2026-11-10', 0)],
            'range-without-archive' => [$this->rule('nb_visits', 'day', '2026-11-10,2026-11-12', 0)],
            'before-any-data' => [$this->rule('nb_visits', 'day', '2026-10-01', 0)],
        ]);

        $this->assertResults([
            'day-without-archive' => false,
            'range-without-archive' => false,
            'before-any-data' => false,
        ]);
    }

    public function testAPeriodWithoutAnyArchiveAddsNothing(): void
    {
        // no website has visits on 2026-11-04, so Matomo stores no archive for it
        $this->evaluate([
            'range-with-a-day-without-archive' => [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-04', 5)],
            'range-above' => [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-04', 6)],
        ]);

        $this->assertResults(['range-with-a-day-without-archive' => true, 'range-above' => false]);
    }

    public function testADateMatomoRejectsFailsOnlyItsOwnCampaign(): void
    {
        $this->evaluate([
            'before-1991-day' => [$this->rule('nb_visits', 'day', '1990-01-01', 0)],
            'before-1991-range' => [$this->rule('nb_visits', 'day', '1990-01-01,1990-01-02', 0)],
            'visits-at-min' => [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 5)],
        ]);

        $this->assertResults(['before-1991-day' => false, 'before-1991-range' => false, 'visits-at-min' => true]);
    }

    public function testEvaluatingNeverArchivesNorSendsRequests(): void
    {
        $before = $this->countArchiveRows();

        $this->evaluate([
            'a' => [$this->rule('nb_visits', 'day', '2026-11-10', 0)],
            'b' => [$this->rule('nb_visits', 'week', '2026-11-10', 0)],
            'c' => [$this->rule('nb_conversions', 'day', 'previous30', 0)],
            'd' => [$this->rule('nb_visits', 'year', Date::factory('today')->toString(), 0)],
        ]);

        $this->assertSame($before, $this->countArchiveRows());
        $this->assertSame(0, $this->outboundRequests);
        $this->assertResults(['a' => false, 'b' => false, 'c' => false, 'd' => false]);
    }

    /**
     * @dataProvider getRelativeDates
     */
    public function testRelativeDatesEndOnTheLastPeriodEndedInEveryTimezone(string $now, string $period, string $date, int $min, bool $expected): void
    {
        Date::$now = Date::factory($now)->getTimestamp();

        try {
            $this->evaluate(['a' => [$this->rule('nb_visits', $period, $date, $min)]]);
        } finally {
            Date::$now = null;
        }

        $this->assertResults(['a' => $expected]);
    }

    public function getRelativeDates(): iterable
    {
        // at 03:00 UTC on Nov 4 it is still Nov 3 at UTC-12, so yesterday is Nov 2 (3 visits), not Nov 3 (2)
        yield 'yesterday early in the UTC day' => ['2026-11-04 03:00:00', 'day', 'yesterday', 3, true];
        yield 'yesterday once UTC-12 has moved on' => ['2026-11-04 13:00:00', 'day', 'yesterday', 3, false];
        yield 'yesterday once UTC-12 has moved on, at its total' => ['2026-11-04 13:00:00', 'day', 'yesterday', 2, true];
        // Nov 2 and 3, rather than Nov 3 and 4, which has no archive
        yield 'previousN early in the UTC day' => ['2026-11-05 03:00:00', 'day', 'previous2', 5, true];
        // Monday Nov 9 has not begun at UTC-12, so the last week ended is Oct 26 to Nov 1
        yield 'previous week early on a UTC Monday' => ['2026-11-09 03:00:00', 'week', 'previous1', 5, false];
        yield 'previous week once UTC-12 has reached Monday' => ['2026-11-09 13:00:00', 'week', 'previous1', 5, true];
        yield 'previous month early on the first UTC day' => ['2026-12-01 03:00:00', 'month', 'previous1', 5, false];
        yield 'previous month once UTC-12 has reached the first' => ['2026-12-01 13:00:00', 'month', 'previous1', 5, true];
        // November and December 2026, across the year boundary
        yield 'previousN months into a new year' => ['2027-01-01 13:00:00', 'month', 'previous2', 5, true];
        yield 'previous year early on the first UTC day' => ['2026-01-01 03:00:00', 'year', 'previous1', 1, false];
        yield 'previous year once UTC-12 has reached the first' => ['2026-01-01 13:00:00', 'year', 'previous1', 1, true];
    }

    public function testAnInvalidatedArchiveNeverMatches(): void
    {
        StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([1], [Date::factory('2026-11-02')], 'day');

        $this->evaluate([
            'invalidated' => [$this->rule('nb_visits', 'day', '2026-11-02', 0)],
            'other-day' => [$this->rule('nb_visits', 'day', '2026-11-03', 2)],
        ]);

        $this->assertResults(['invalidated' => false, 'other-day' => true]);
    }

    public function testAnInvalidatedArchiveOfOneWebsiteLeavesTheOtherWebsitesCounted(): void
    {
        StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([2], [Date::factory('2026-11-03')], 'day');

        $this->evaluate([
            'website-1-only' => [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 3)],
            'both-websites' => [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 4)],
        ]);

        $this->assertResults(['website-1-only' => true, 'both-websites' => false]);
    }

    public function testAnArchiveOfAPeriodNotYetEndedNeverMatches(): void
    {
        // frozen, so a UTC midnight passing mid-test cannot move "today" between the steps
        Date::$now = Date::getNowTimestamp();
        try {
            $this->assertArchiveOfTodayNeverMatches();
        } finally {
            Date::$now = null;
        }
    }

    private function assertArchiveOfTodayNeverMatches(): void
    {
        $today = Date::factory('today')->toString();
        self::trackVisit(1, $today . ' 00:00:01', 3);

        StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([1], [Date::factory($today)], 'day');
        Request::processRequest('VisitsSummary.get', ['idSite' => 1, 'period' => 'day', 'date' => $today]);

        $this->assertGreaterThan(0, (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . ArchiveTableCreator::getNumericTable(Date::factory($today)) . " WHERE idsite = 1 AND date1 = ? AND period = 1 AND name = 'nb_visits'",
            [$today]
        ));

        $this->evaluate(['today' => [$this->rule('nb_visits', 'day', $today, 0)]]);

        $this->assertResults(['today' => false]);
    }

    public function testCampaignsWithoutRulesGetNoResult(): void
    {
        $this->store->save(['campaigns' => [$this->campaign('none', null)], 'invitationIntervalMonths' => 12]);

        StaticContainer::get(MetricEvaluator::class)->evaluate();

        $this->assertNull($this->results->getResults()['none'] ?? null);
    }

    public function testAListStoredByAnotherProcessDuringTheEvaluationKeepsItsOwnResults(): void
    {
        $this->evaluate(['a' => [$this->rule('nb_visits', 'day', '2026-11-02', 1)]], ListStoredMeanwhileMetricEvaluator::class);

        $this->store->clearCache();
        $this->assertSame(Date::getNowTimestamp() + 60, $this->store->getRefreshedAt());
        Option::clearCachedOption('Feedback.surveyCampaignMetricResults');
        $stored = json_decode((string) Option::get('Feedback.surveyCampaignMetricResults'), true);
        $this->assertSame(Date::getNowTimestamp(), $stored['refreshedAt']);
        $this->assertNull($stored['results']);
    }

    public function testTheRefreshEventEvaluatesTheStoredList(): void
    {
        $this->store->save([
            'campaigns' => [$this->campaign('a', [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 5)])],
            'invitationIntervalMonths' => 12,
        ]);
        $this->assertNull($this->results->getResults()['a'] ?? null);

        Piwik::postEvent('Feedback.surveyCampaignsRefreshed');

        $this->assertTrue($this->results->getResults()['a'] ?? null);
    }

    /**
     * @param array<string, list<array<string, mixed>>> $rulesByCampaign
     */
    private function evaluate(array $rulesByCampaign, string $evaluatorClass = MetricEvaluator::class, ?LoggerInterface $logger = null): void
    {
        $campaigns = [];
        foreach ($rulesByCampaign as $id => $rules) {
            $campaigns[] = $this->campaign($id, $rules);
        }
        $this->store->save(['campaigns' => $campaigns, 'invitationIntervalMonths' => 12]);

        $evaluator = null === $logger
            ? StaticContainer::get($evaluatorClass)
            : StaticContainer::getContainer()->make($evaluatorClass, ['logger' => $logger]);
        $evaluator->evaluate();
    }

    /**
     * @param array<string, bool> $expected
     */
    private function assertResults(array $expected): void
    {
        $actual = [];
        foreach (array_keys($expected) as $id) {
            $actual[$id] = $this->results->getResults()[$id] ?? null;
        }

        $this->assertSame($expected, $actual);
    }

    /**
     * @param list<array<string, mixed>>|null $rules
     * @return array<string, mixed>
     */
    private function campaign(string $id, ?array $rules): array
    {
        $campaign = [
            'id' => $id,
            'enabled' => true,
            'endDate' => '2099-12-31',
            'surveyUrl' => 'https://example-survey-tool.com/s/' . $id,
            'percentage' => 100,
        ];
        if (null !== $rules) {
            $campaign['metrics'] = $rules;
        }

        return $campaign;
    }

    /**
     * @param int|float $min
     * @return array<string, mixed>
     */
    private function rule(string $metric, string $period, string $date, $min): array
    {
        return ['metric' => $metric, 'period' => $period, 'date' => $date, 'min' => $min];
    }

    /**
     * @return array<string, int>
     */
    private function countArchiveRows(): array
    {
        $counts = [];
        foreach (ArchiveTableCreator::getTablesArchivesInstalled() as $table) {
            $counts[$table] = (int) Db::fetchOne('SELECT COUNT(*) FROM ' . $table);
        }
        $counts['invalidations'] = (int) Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('archive_invalidations'));

        return $counts;
    }

    private function setBrowserArchiving(bool $enabled): void
    {
        $general = Config::getInstance()->General;
        $general['enable_browser_archiving_triggering'] = (int) $enabled;
        $general['browser_archiving_disabled_enforce'] = (int) !$enabled;
        Config::getInstance()->General = $general;
    }

    private static function trackVisit(int $idSite, string $dateTime, int $pageViews): void
    {
        $tracker = Fixture::getTracker($idSite, $dateTime, true, true);
        $tracker->setTokenAuth(Fixture::getTokenAuth());
        $tracker->setNewVisitorId();

        for ($pageView = 0; $pageView < $pageViews; $pageView++) {
            $tracker->setForceVisitDateTime(Date::factory($dateTime)->addPeriod($pageView, 'minute')->getDatetime());
            $tracker->setUrl('https://example.org/page-' . $pageView);
            Fixture::checkResponse($tracker->doTrackPageView('Page ' . $pageView));
        }
    }
}

class OneWebsitePerQueryMetricEvaluator extends MetricEvaluator
{
    protected const SITES_PER_QUERY = 1;
}

/**
 * Stores a newer list behind the option cache while reading, as a refresh in another process would.
 */
class ListStoredMeanwhileMetricEvaluator extends MetricEvaluator
{
    protected function readTotal(MetricRule $rule): ?float
    {
        $list = json_encode(['refreshedAt' => Date::getNowTimestamp() + 60, 'invitationIntervalMonths' => 12, 'campaigns' => []]);
        Db::query('UPDATE `' . Common::prefixTable('option') . '` SET option_value = ? WHERE option_name = ?', [$list, 'Feedback.surveyCampaigns']);

        return parent::readTotal($rule);
    }
}
