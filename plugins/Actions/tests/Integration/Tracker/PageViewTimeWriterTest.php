<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Actions\tests\Integration\Tracker;

use Piwik\Common;
use Piwik\Config;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Plugins\Actions\Tracker\ActionsRequestProcessor;
use Piwik\Plugins\Actions\Tracker\PageViewTimeWriter;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker;
use Piwik\Tracker\Action;
use Piwik\Tracker\Cache;
use Piwik\Tracker\Request;
use Piwik\Tracker\Visit\VisitProperties;

/**
 * Integration tests for accurate per-pageview time-spent capture.
 *
 * Covers:
 *  - PV with pv_id inserts a row with time_spent = 0
 *  - Follow-up event with the same pv_id updates time_spent
 *  - Heartbeat (ping=1) with the same pv_id updates time_spent
 *  - A second PV with a *different* pv_id does NOT collapse the first row (per-tab attribution)
 *  - PV without pv_id is recorded with NULL idpageview
 *  - Non-PV without pv_id closes the most recent pageview row
 *  - A hit for a pv_id shared by a pageview and a site search of the same second updates the later row
 *  - Non-ASCII pv_id is treated as absent (idpageview is an ascii-only column)
 *  - time_spent is capped at visit_standard_length
 *  - Kill-switch (record_accurate_page_view_time = 0) disables all writes
 *  - Kill-switch can be applied per site via a [Tracker_N] config section
 *  - Client-supplied pv_time is used as the hit's measurement (override, no-shrink, cap,
 *    zero/missing fallback, ignored on the initial pageview, superseded by the wall-clock
 *    close when the visitor navigates on)
 *  - Inside a tracker transaction (bulk / queued tracking) the same rows are written
 *  - The first hit of a new visit does not query for a row to close or update
 *  - A hit that would not change the stored time sends no UPDATE, also inside a transaction
 *  - On a long visit, a hit reads one row to find the one it updates
 *  - The table layout of Matomo 6.0 gets the same rows, for the time before the update has run
 *  - A writer error fails a tracker transaction, but is only logged for a single request
 *  - A row its own heartbeat ping (ping=1&hb=1) measured is not raised by a later pageview, while
 *    manual and cookie-consent pings (ping=1 alone) leave the navigation close as it was
 *
 * @group Actions
 * @group PageViewTime
 * @group Plugins
 * @group Tracker
 */
class PageViewTimeWriterTest extends IntegrationTestCase
{
    /** @var string base of all timestamps used in this test, within the last 24h to avoid the token_auth requirement. */
    private $baseTime;

    public function setUp(): void
    {
        parent::setUp();

        // Midday, so no hit of a test falls on the next day and starts a new visit. A time this far
        // back needs a valid token_auth, hence the super user.
        $this->baseTime = date('Y-m-d', time() - 86400) . ' 12:00:00';

        Fixture::createSuperUser(true);
        Fixture::createWebsite(date('Y-m-d 00:00:00', time() - 86400));
        Cache::deleteTrackerCache();
    }

    public function tearDown(): void
    {
        $config = Config::getInstance();
        $tracker = $config->Tracker;
        $tracker['record_accurate_page_view_time'] = 1;
        $config->Tracker = $tracker;
        $config->Tracker_1 = [];

        parent::tearDown();
    }

    public function testPageViewInsertsSingleRowWithZeroTime()
    {
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('abc123');
        $tracker->setUrl('https://example.org/landing');
        Fixture::checkResponse($tracker->doTrackPageView('Landing'));

        $rows = $this->fetchPageViewTimeRows();

        $this->assertCount(1, $rows);
        $this->assertSame('abc123', $rows[0]['idpageview']);
        $this->assertSame(0, (int) $rows[0]['time_spent']);
        $this->assertNotNull($rows[0]['idaction_url']);
        $this->assertSame($this->baseTime, $rows[0]['server_time']);
    }

    public function testEventAfterPageViewUpdatesTimeSpentOnSameRow()
    {
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('abc123');
        $tracker->setUrl('https://example.org/landing');
        Fixture::checkResponse($tracker->doTrackPageView('Landing'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 25));
        Fixture::checkResponse($tracker->doTrackEvent('Engagement', 'scroll'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        $this->assertSame('abc123', $rows[0]['idpageview']);
        $this->assertSame(25, (int) $rows[0]['time_spent']);
    }

    public function testEventForAPvIdTheVisitHasNoRowForWritesNothing()
    {
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('abc123');
        $tracker->setUrl('https://example.org/landing');
        Fixture::checkResponse($tracker->doTrackPageView('Landing'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 25));
        $tracker->setPageviewId('zzz999');
        Fixture::checkResponse($tracker->doTrackEvent('Engagement', 'scroll'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        $this->assertSame('abc123', $rows[0]['idpageview']);
        $this->assertSame(0, (int) $rows[0]['time_spent']);
    }

    public function testPingHeartbeatWithSamePvIdUpdatesTimeSpent()
    {
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('abc123');
        $tracker->setUrl('https://example.org/landing');
        Fixture::checkResponse($tracker->doTrackPageView('Landing'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 30));
        $tracker->setDebugStringAppend('&ping=1');
        Fixture::checkResponse($tracker->doTrackPageView('Landing'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        $this->assertSame(30, (int) $rows[0]['time_spent']);
    }

    public function testSecondPageViewWithDifferentPvIdClosesFirstRowAndCreatesSeparate()
    {
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('aaaaaa');
        $tracker->setUrl('https://example.org/page-a');
        Fixture::checkResponse($tracker->doTrackPageView('Page A'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 20));
        $tracker->setPageviewId('bbbbbb');
        $tracker->setUrl('https://example.org/page-b');
        Fixture::checkResponse($tracker->doTrackPageView('Page B'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(2, $rows, 'Each tab/pv_id gets its own row');

        // Rows are ordered by idpageviewtime ASC in fetchPageViewTimeRows().
        $this->assertSame('aaaaaa', $rows[0]['idpageview']);
        $this->assertSame('bbbbbb', $rows[1]['idpageview']);
        $this->assertSame(
            20,
            (int) $rows[0]['time_spent'],
            'Second PV insert closes the first PV row to the gap between them'
        );
        $this->assertSame(0, (int) $rows[1]['time_spent']);
    }

    public function testEventForFirstTabDoesNotTouchSecondTabRow()
    {
        // Multi-tab attribution: an event tagged with pv_id=aaaaaa should only update Tab A.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('aaaaaa');
        $tracker->setUrl('https://example.org/page-a');
        Fixture::checkResponse($tracker->doTrackPageView('Page A'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 10));
        $tracker->setPageviewId('bbbbbb');
        $tracker->setUrl('https://example.org/page-b');
        Fixture::checkResponse($tracker->doTrackPageView('Page B'));

        // Event tagged for Tab A (older tab) arrives after Tab B is open.
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 50));
        $tracker->setPageviewId('aaaaaa');
        $tracker->setUrl('https://example.org/page-a');
        Fixture::checkResponse($tracker->doTrackEvent('Engagement', 'scroll'));

        $rowsByPvId = $this->fetchRowsByPvId();

        $this->assertSame(50, (int) $rowsByPvId['aaaaaa']['time_spent'], 'Tab A absorbs the event time');
        $this->assertSame(0, (int) $rowsByPvId['bbbbbb']['time_spent'], 'Tab B must not change');
    }

    public function testTimeSpentCappedAtVisitStandardLength()
    {
        // Force a tight cap so we can verify it without firing requests across the visit window.
        $config = Config::getInstance();
        $tracker = $config->Tracker;
        $tracker['visit_standard_length'] = 60;
        $config->Tracker = $tracker;
        Cache::deleteTrackerCache();

        $matomoTracker = $this->getTracker($this->baseTime);
        $matomoTracker->setPageviewId('capcap');
        $matomoTracker->setUrl('https://example.org/long');
        Fixture::checkResponse($matomoTracker->doTrackPageView('Long'));

        // 300s later, well past our 60s cap.
        $matomoTracker->setForceVisitDateTime($this->offset($this->baseTime, 300));
        $matomoTracker->setDebugStringAppend('&ping=1');
        Fixture::checkResponse($matomoTracker->doTrackPageView('Long'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertNotEmpty($rows);
        $this->assertLessThanOrEqual(60, (int) $rows[0]['time_spent']);
    }

    public function testPageViewWithoutExplicitPvIdStillInsertsRow()
    {
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setUrl('https://example.org/no-pvid');
        Fixture::checkResponse($tracker->doTrackPageView('No pv_id'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        // MatomoTracker auto-generates a pv_id client-side when none is set explicitly, so we only
        // assert that exactly one row exists and the time_spent baseline is correct.
        $this->assertSame(0, (int) $rows[0]['time_spent']);
        $this->assertNotNull($rows[0]['idaction_url']);
    }

    public function testEventWithoutPvIdClosesTheMostRecentPageView()
    {
        // Simulate a tracker that doesn't emit pv_id (older SDKs / server-side libs). setPageviewId('')
        // suppresses the auto-generated pv_id while leaving everything else intact. An event's own
        // idaction_url is a TYPE_EVENT row, so it cannot be matched by idaction; the writer instead
        // closes the most recent row, which is the page the legacy path credits too. Legacy cannot
        // fill this in: events are excluded from the legacy time query entirely.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('');
        $tracker->setUrl('https://example.org/no-pvid');
        Fixture::checkResponse($tracker->doTrackPageView('No pv_id'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 15));
        $tracker->setPageviewId('');
        $tracker->setUrl('https://example.org/no-pvid');
        Fixture::checkResponse($tracker->doTrackEvent('Engagement', 'click'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['idpageview']);
        $this->assertSame(15, (int) $rows[0]['time_spent'], 'A pv_id-less event closes the most recent pageview row');
    }

    public function testNonAsciiPvIdIsHashedInsteadOfFailingTheWrite()
    {
        // idpageview is CHAR(6) CHARACTER SET ascii while log_link_visit_action.idpageview is
        // utf8mb4: a crafted pv_id like 'ééé' (6 bytes of valid UTF-8) passes the llva insert
        // but would make the pvt INSERT fail under strict SQL mode. Keying it by a hash keeps
        // the row, and keeps the id usable, so a later hit still finds this page view.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('ééé');
        $tracker->setUrl('https://example.org/landing');
        Fixture::checkResponse($tracker->doTrackPageView('Landing'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 15));
        Fixture::checkResponse($tracker->doPing());

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{6}$/', (string) $rows[0]['idpageview']);
        $this->assertSame(15, (int) $rows[0]['time_spent']);
    }

    public function testPunctuatedPvIdIsKeptRatherThanTreatedAsAbsent()
    {
        // A site setting its own id through setPageViewId() can use characters the JS tracker
        // never generates. The ascii column stores them, so the writer must attribute by id
        // instead of falling back to closing whichever row happens to be most recent.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('p_001');
        $tracker->setUrl('https://example.org/landing');
        Fixture::checkResponse($tracker->doTrackPageView('Landing'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 10));
        $tracker->setPageviewId('p_002');
        $tracker->setUrl('https://example.org/second');
        Fixture::checkResponse($tracker->doTrackPageView('Second'));

        // Carries the first page's id, so it must close that row and not the newer one.
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 40));
        $tracker->setPageviewId('p_001');
        Fixture::checkResponse($tracker->doTrackEvent('Video', 'play'));

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(['p_001', 'p_002'], array_keys($rows));
        $this->assertSame(40, (int) $rows['p_001']['time_spent']);
        $this->assertSame(0, (int) $rows['p_002']['time_spent']);
    }

    public function testOverlongPvIdsThatShareAPrefixStillSelectTheirOwnRow()
    {
        // Both ids share their first six characters. Truncating before checking would store
        // one id for both page views, and the later hit would then grow the wrong row.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('pageview-1');
        $tracker->setUrl('https://example.org/landing');
        Fixture::checkResponse($tracker->doTrackPageView('Landing'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 10));
        $tracker->setPageviewId('pageview-2');
        $tracker->setUrl('https://example.org/second');
        Fixture::checkResponse($tracker->doTrackPageView('Second'));

        // Back on the first page, which is no longer the most recent row.
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 40));
        $tracker->setPageviewId('pageview-1');
        Fixture::checkResponse($tracker->doTrackEvent('Video', 'play'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(2, $rows);
        $this->assertNotSame($rows[0]['idpageview'], $rows[1]['idpageview']);
        $this->assertNotNull($rows[0]['idpageview']);

        // The event reached the first page view, not the newer one.
        $this->assertSame(40, (int) $rows[0]['time_spent']);
        $this->assertSame(0, (int) $rows[1]['time_spent']);
    }

    public function testSiteSearchAfterPageviewInsertsSeparateRowAndClosesPreviousPage()
    {
        // A site-search hit shares pv_id with the parent page (the JS tracker does not rotate
        // pv_id between them) but produces its own log_link_visit_action row. The writer
        // records it like a page-view so the idlink_va-keyed anti-join on the archive side has
        // an exact per-action match and cannot double-count.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('shared');
        $tracker->setUrl('https://example.org/results');
        Fixture::checkResponse($tracker->doTrackPageView('Results page'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 12));
        Fixture::checkResponse($tracker->doTrackSiteSearch('shoes', 'catalog', 3));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(2, $rows, 'Site search gets its own row alongside the page-view');

        // Rows are ordered by idpageviewtime ASC.
        $this->assertSame('shared', $rows[0]['idpageview']);
        $this->assertSame('shared', $rows[1]['idpageview']);
        $this->assertSame(12, (int) $rows[0]['time_spent'], 'Search hit closes the parent page');
        $this->assertSame(0, (int) $rows[1]['time_spent']);
    }

    public function testHitForAPvIdSharedByTwoRowsOfOneSecondUpdatesTheLaterRow()
    {
        // Two rows of one second tie on server_time, and the pv_id lookup breaks the tie by
        // idpageviewtime. The row tracked last has to win on every database engine.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('shared');
        $tracker->setUrl('https://example.org/results');
        Fixture::checkResponse($tracker->doTrackPageView('Results page'));
        Fixture::checkResponse($tracker->doTrackSiteSearch('shoes', 'catalog', 3));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 30));
        Fixture::checkResponse($tracker->doTrackEvent('Engagement', 'scroll'));

        // Rows are ordered by idpageviewtime ASC.
        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(2, $rows);
        $this->assertSame('shared', $rows[0]['idpageview']);
        $this->assertSame('shared', $rows[1]['idpageview']);
        $this->assertSame($rows[0]['server_time'], $rows[1]['server_time']);
        $this->assertNotSame($rows[0]['idaction_url'], $rows[1]['idaction_url'], 'The second row is the site search');
        $this->assertSame(0, (int) $rows[0]['time_spent'], 'The pageview row stays as it was');
        $this->assertSame(30, (int) $rows[1]['time_spent'], 'The site search row gets the time');
    }

    public function testClientPvTimeOverridesServerSideCalculation()
    {
        // The tracker JS counts focused time itself and ships the seconds via &pv_time. The
        // writer should trust that number instead of computing (now − server_time). Useful for
        // privacy browsers that drop unload pings, and for trackers that want to send a smaller
        // focused-only number rather than total tab-open time.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('cltime');
        $tracker->setUrl('https://example.org/client-time');
        Fixture::checkResponse($tracker->doTrackPageView('Client time'));

        // Server clock advances 60s but the client says it was only on the page for 12s
        // (e.g. focused-only). The writer must trust the client value, not (60 − 0).
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 60));
        $tracker->setDebugStringAppend('&ping=1&' . PageViewTimeWriter::PARAM_PV_TIME . '=12');
        Fixture::checkResponse($tracker->doTrackPageView('Client time'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        $this->assertSame(12, (int) $rows[0]['time_spent']);
    }

    public function testClientPvTimeNeverShrinksAnEarlierLargerObservation()
    {
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('grow12');
        $tracker->setUrl('https://example.org/client-time');
        Fixture::checkResponse($tracker->doTrackPageView('Client time'));

        // First ping: server clock at +30s, client claims 25s (focused only).
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 30));
        $tracker->setDebugStringAppend('&ping=1&' . PageViewTimeWriter::PARAM_PV_TIME . '=25');
        Fixture::checkResponse($tracker->doTrackPageView('Client time'));

        // Second ping arrives later but with a *smaller* client value (e.g. browser tab idle
        // throttled the counter). GREATEST() must keep the earlier 25s, not regress to 10s.
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 60));
        $tracker->setDebugStringAppend('&ping=1&' . PageViewTimeWriter::PARAM_PV_TIME . '=10');
        Fixture::checkResponse($tracker->doTrackPageView('Client time'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        $this->assertSame(25, (int) $rows[0]['time_spent']);
    }

    public function testClientPvTimeIsCappedAtElapsedTime()
    {
        // A misbehaving or malicious client sending an absurd pv_time must never record more
        // time than the server saw pass since the pageview, here 30s.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('bigpvt');
        $tracker->setUrl('https://example.org/client-time');
        Fixture::checkResponse($tracker->doTrackPageView('Client time'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 30));
        $tracker->setDebugStringAppend('&ping=1&' . PageViewTimeWriter::PARAM_PV_TIME . '=99999999');
        Fixture::checkResponse($tracker->doTrackPageView('Client time'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        $this->assertSame(30, (int) $rows[0]['time_spent']);
    }

    public function testClientPvTimeCannotInflateTimeWhenNextPageviewClosesTheRow()
    {
        // The close goes through GREATEST() too, so an inflated pv_time would survive it. The
        // row must hold the 10s that actually passed, not the 1800s the client claimed at +2s.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('infl01');
        $tracker->setUrl('https://example.org/page-a');
        Fixture::checkResponse($tracker->doTrackPageView('Page A'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 2));
        $tracker->setDebugStringAppend('&ping=1&' . PageViewTimeWriter::PARAM_PV_TIME . '=1800');
        Fixture::checkResponse($tracker->doTrackPageView('Page A'));

        $tracker->setDebugStringAppend('');
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 10));
        $tracker->setPageviewId('infl02');
        $tracker->setUrl('https://example.org/page-b');
        Fixture::checkResponse($tracker->doTrackPageView('Page B'));

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(10, (int) $rows['infl01']['time_spent']);
        $this->assertSame(0, (int) $rows['infl02']['time_spent']);
    }

    public function testClientPvTimeOnOutOfOrderPingDoesNotChangeTheRow()
    {
        // A ping timed before its pageview has no elapsed time to cap against, so the client
        // value must not be applied, the same as the server-side calculation in that case.
        $tracker = $this->getTracker($this->offset($this->baseTime, 10));
        $tracker->setPageviewId('order1');
        $tracker->setUrl('https://example.org/client-time');
        Fixture::checkResponse($tracker->doTrackPageView('Client time'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 5));
        $tracker->setDebugStringAppend('&ping=1&' . PageViewTimeWriter::PARAM_PV_TIME . '=60');
        Fixture::checkResponse($tracker->doTrackPageView('Client time'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        $this->assertSame(0, (int) $rows[0]['time_spent']);
    }

    public function testClientPvTimeZeroFallsBackToServerCalculation()
    {
        // pv_time=0 is treated as "no client override", not "the user spent 0s here": a stored
        // time_spent of 0 is already reserved as the archiver's "not measured yet" sentinel
        // (see ActionReports::archiveDayActionsTime()). Trusting a client 0 would make the
        // visitor log and Actions report disagree on the last page of a visit. So we fall
        // back to the server-side (now − server_time) calculation.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('zero01');
        $tracker->setUrl('https://example.org/pv-zero');
        Fixture::checkResponse($tracker->doTrackPageView('Zero'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 20));
        $tracker->setDebugStringAppend('&ping=1&' . PageViewTimeWriter::PARAM_PV_TIME . '=0');
        Fixture::checkResponse($tracker->doTrackPageView('Zero'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        $this->assertSame(20, (int) $rows[0]['time_spent']);
    }

    public function testClientPvTimeOnInitialPageviewRequestIsIgnored()
    {
        // Pageview rows are always inserted at time_spent = 0; pv_time only applies to
        // follow-up hits that carry the same pv_id. A pv_time sent with the pageview request
        // itself is ignored — there is nothing measured yet for a page that just opened.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('ins001');
        $tracker->setUrl('https://example.org/first');
        $tracker->setDebugStringAppend('&' . PageViewTimeWriter::PARAM_PV_TIME . '=50');
        Fixture::checkResponse($tracker->doTrackPageView('First'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        $this->assertSame(0, (int) $rows[0]['time_spent']);
    }

    public function testClientPvTimeIsSupersededByWallClockWhenNextPageviewClosesTheRow()
    {
        // pv_time can only ever *raise* time_spent: every measurement settles through
        // GREATEST(). When the visitor navigates on, closePreviousPageView() applies the
        // server-side wall-clock difference to the previous row, which wins over a smaller
        // focused-only client count. A smaller pv_time therefore only survives on rows the
        // server never re-measures — the last page of a visit / abandoned tabs. This test
        // pins that contract so a change to it is a conscious decision.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('mid001');
        $tracker->setUrl('https://example.org/page-a');
        Fixture::checkResponse($tracker->doTrackPageView('Page A'));

        // Client reports 5s of focused time at +10s wall clock.
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 10));
        $tracker->setDebugStringAppend('&ping=1&' . PageViewTimeWriter::PARAM_PV_TIME . '=5');
        Fixture::checkResponse($tracker->doTrackPageView('Page A'));

        // Next pageview at +60s closes the first row with the wall-clock difference (60s),
        // which GREATEST() prefers over the client's smaller 5s.
        $tracker->setDebugStringAppend('');
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 60));
        $tracker->setPageviewId('mid002');
        $tracker->setUrl('https://example.org/page-b');
        Fixture::checkResponse($tracker->doTrackPageView('Page B'));

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(60, (int) $rows['mid001']['time_spent']);
        $this->assertSame(0, (int) $rows['mid002']['time_spent']);
    }

    public function testClientPvTimeMissingFallsBackToServerCalculation()
    {
        // When pv_time isn't sent, the writer continues to use the server-side
        // (now − server_time) calculation. Same as before this feature existed.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('fbk12a');
        $tracker->setUrl('https://example.org/no-pvtime');
        Fixture::checkResponse($tracker->doTrackPageView('No pv_time'));

        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 40));
        Fixture::checkResponse($tracker->doTrackEvent('Engagement', 'click'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(1, $rows);
        $this->assertSame(40, (int) $rows[0]['time_spent']);
    }

    public function testHeartbeatRowIsNotRaisedByALaterPageview()
    {
        // The tab reported 14s when it lost focus or closed. A pageview 5 minutes later, e.g. in a
        // new tab, must not turn that into 300s.
        $tracker = $this->trackPageA();
        $this->trackPing($tracker, 14, true);
        $this->trackPageB($tracker, 300);

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(14, (int) $rows['aaaaaa']['time_spent']);
        $this->assertSame(1, (int) $rows['aaaaaa']['has_heartbeat']);
        $this->assertSame(0, (int) $rows['bbbbbb']['has_heartbeat']);
    }

    public function testHeartbeatRowStillAtZeroIsClosedByALaterPageview()
    {
        // A heartbeat in the second of its pageview measures 0s, which the reports read as not
        // measured and fill with the gap. The row has to say the same.
        $tracker = $this->trackPageA();
        $this->trackPing($tracker, 0, true);
        $this->trackPageB($tracker, 300);

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(300, (int) $rows['aaaaaa']['time_spent']);
        $this->assertSame(1, (int) $rows['aaaaaa']['has_heartbeat']);
    }

    public function testPingWithoutHeartbeatMarkerStillLetsTheNextPageviewCloseTheRow()
    {
        // tracker.ping() and the ping sent when cookie consent is given say nothing about the
        // visitor leaving the page, so the navigation gap still applies.
        $tracker = $this->trackPageA();
        $this->trackPing($tracker, 5, false);
        $this->trackPageB($tracker, 60);

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(60, (int) $rows['aaaaaa']['time_spent']);
        $this->assertSame(0, (int) $rows['aaaaaa']['has_heartbeat']);
    }

    public function testHeartbeatMarkerWithoutPingIsIgnored()
    {
        $tracker = $this->trackPageA();
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 5));
        $tracker->setDebugStringAppend('&hb=1');
        Fixture::checkResponse($tracker->doTrackEvent('Engagement', 'scroll'));
        $tracker->setDebugStringAppend('');
        $this->trackPageB($tracker, 60);

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(60, (int) $rows['aaaaaa']['time_spent']);
        $this->assertSame(0, (int) $rows['aaaaaa']['has_heartbeat']);
    }

    public function testEventThenNextPageviewStillClosesTheRowWithTheGap()
    {
        $tracker = $this->trackPageA();
        $this->trackEvent($tracker, 5);
        $this->trackPageB($tracker, 60);

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(60, (int) $rows['aaaaaa']['time_spent']);
    }

    public function testEventInTheSameSecondAsTheHeartbeatDoesNotReopenTheRow()
    {
        $tracker = $this->trackPageA();
        $this->trackPing($tracker, 14, true);
        $this->trackEvent($tracker, 14);
        $this->trackPageB($tracker, 300);

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(14, (int) $rows['aaaaaa']['time_spent']);
        $this->assertSame(1, (int) $rows['aaaaaa']['has_heartbeat']);
    }

    public function testEventAfterTheHeartbeatGrowsTheRowButTheNextPageviewDoesNot()
    {
        // The visitor came back and did something at 40s. No heartbeat followed before they
        // moved on, so 40s is the last the page itself reported.
        $tracker = $this->trackPageA();
        $this->trackPing($tracker, 14, true);
        $this->trackEvent($tracker, 40);
        $this->trackPageB($tracker, 90);

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(40, (int) $rows['aaaaaa']['time_spent']);
        $this->assertSame(1, (int) $rows['aaaaaa']['has_heartbeat']);
    }

    public function testSiteSearchOfTheSamePageViewStillClosesAHeartbeatRow()
    {
        // The visitor came back to the page and searched on it. The search gets its own row, and
        // as it carries the page's pv_id it still reports how long the page was open.
        $tracker = $this->trackPageA();
        $this->trackPing($tracker, 14, true);
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 60));
        Fixture::checkResponse($tracker->doTrackSiteSearch('shoes', 'catalog', 3));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(2, $rows);
        $this->assertSame(60, (int) $rows[0]['time_spent']);
        $this->assertSame(1, (int) $rows[0]['has_heartbeat']);
    }

    public function testSiteSearchOfAnotherPageViewDoesNotRaiseAHeartbeatRow()
    {
        $tracker = $this->trackPageA();
        $this->trackPing($tracker, 14, true);
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, 60));
        $tracker->setPageviewId('bbbbbb');
        Fixture::checkResponse($tracker->doTrackSiteSearch('shoes', 'catalog', 3));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertCount(2, $rows);
        $this->assertSame(14, (int) $rows[0]['time_spent']);
    }

    public function testHeartbeatRowKeepsItsValueWhenTheVisitorReturnsAndNavigatesWithoutANewHeartbeat()
    {
        // Accepted limitation: the page lost focus at 20s (another window, an embedded iframe),
        // the visitor came back and clicked a link before the tracker sent another heartbeat.
        $tracker = $this->trackPageA();
        $this->trackPing($tracker, 20, true);
        $this->trackPageB($tracker, 320);

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(20, (int) $rows['aaaaaa']['time_spent']);
    }

    public function testClosingHeartbeatSentBeforeTheNextPageViewExtendsTheRow()
    {
        // The JavaScript tracker sends one more heartbeat for a page it already pinged for
        // just before it tracks the next page view.
        $tracker = $this->trackPageA();
        $this->trackPing($tracker, 20, true);
        $this->trackPing($tracker, 320, true);
        $this->trackPageB($tracker, 320);

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(320, (int) $rows['aaaaaa']['time_spent']);
        $this->assertSame(1, (int) $rows['aaaaaa']['has_heartbeat']);
    }

    public function testClosingHeartbeatArrivingAfterTheNextPageViewStillExtendsTheRow()
    {
        // Both requests leave the browser back to back, so the server can receive them in either order.
        $tracker = $this->trackPageA();
        $this->trackPing($tracker, 20, true);
        $this->trackPageB($tracker, 320);
        $tracker->setPageviewId('aaaaaa');
        $this->trackPing($tracker, 320, true);

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(320, (int) $rows['aaaaaa']['time_spent']);
        $this->assertSame(1, (int) $rows['aaaaaa']['has_heartbeat']);
        $this->assertSame(0, (int) $rows['bbbbbb']['time_spent']);
    }

    public function testOutOfOrderHeartbeatMarksTheRowWithoutLoweringIt()
    {
        $tracker = $this->trackPageA();
        $this->trackEvent($tracker, 30);
        $this->trackPing($tracker, 10, true);

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(30, (int) $rows['aaaaaa']['time_spent']);
        $this->assertSame(1, (int) $rows['aaaaaa']['has_heartbeat']);
    }

    public function testEventWithoutPvIdDoesNotRaiseAHeartbeatRow()
    {
        $tracker = $this->trackPageA();
        $this->trackPing($tracker, 14, true);

        $tracker->setPageviewId('');
        $this->trackEvent($tracker, 100);

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(14, (int) $rows['aaaaaa']['time_spent']);
    }

    public function testKillSwitchIgnoresHeartbeats()
    {
        $config = Config::getInstance();
        $config->Tracker_1 = ['record_accurate_page_view_time' => 0];
        Cache::deleteTrackerCache();

        $tracker = $this->trackPageA();
        $this->trackPing($tracker, 14, true);
        $this->trackPageB($tracker, 300);

        $this->assertSame([], $this->fetchPageViewTimeRows());
    }

    public function testKillSwitchDisablesAllWrites()
    {
        $config = Config::getInstance();
        $tracker = $config->Tracker;
        $tracker['record_accurate_page_view_time'] = 0;
        $config->Tracker = $tracker;
        Cache::deleteTrackerCache();

        $matomoTracker = $this->getTracker($this->baseTime);
        $matomoTracker->setPageviewId('killit');
        $matomoTracker->setUrl('https://example.org/off');
        Fixture::checkResponse($matomoTracker->doTrackPageView('Off'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertSame([], $rows, 'Kill-switch must prevent any writes to log_page_view_time');
    }

    public function testKillSwitchCanBeDisabledPerSiteViaTrackerSection()
    {
        // A [Tracker_N] section overrides [Tracker] for site N only; the writer reads the
        // kill-switch with the request's idSite so operators can disable the accurate metric
        // for a single problematic site.
        $config = Config::getInstance();
        $config->Tracker_1 = ['record_accurate_page_view_time' => 0];
        Cache::deleteTrackerCache();

        $matomoTracker = $this->getTracker($this->baseTime);
        $matomoTracker->setPageviewId('killit');
        $matomoTracker->setUrl('https://example.org/off');
        Fixture::checkResponse($matomoTracker->doTrackPageView('Off'));

        $rows = $this->fetchPageViewTimeRows();
        $this->assertSame([], $rows, 'Per-site kill-switch must prevent writes for that site');
    }

    public function testWritesTheSameRowsInsideATrackerTransaction()
    {
        // Bulk and queued tracking run the writer inside a transaction, where it locks the visit
        // row first. That must not change what it writes.
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('aaaaaa');
        $tracker->setUrl('https://example.org/page-a');
        Fixture::checkResponse($tracker->doTrackPageView('Page A'));
        $idVisit = (int) Db::fetchOne('SELECT idvisit FROM ' . Common::prefixTable('log_visit'));

        $pageView = $this->createMock(Action::class);
        $pageView->method('getActionType')->willReturn(Action::TYPE_PAGE_URL);
        $pageView->method('getIdLinkVisitAction')->willReturn(999);
        $pageView->method('getIdActionUrl')->willReturn(1);
        $pageView->method('getIdActionName')->willReturn(2);

        $db = Tracker::getDatabase();
        $transactionId = $db->beginTransaction();
        try {
            $writer = new PageViewTimeWriter();
            $writer->write($pageView, new VisitProperties(['idvisit' => $idVisit]), $this->makeRequest('bbbbbb', 20));
            $writer->write(null, new VisitProperties(['idvisit' => $idVisit]), $this->makeRequest('bbbbbb', 50));
            $db->commit($transactionId);
        } finally {
            Tracker::disconnectCachedDbConnection();
        }

        $rows = $this->fetchRowsByPvId();
        $this->assertCount(2, $rows);
        $this->assertSame(20, (int) $rows['aaaaaa']['time_spent'], 'The new pageview closes the previous one');
        $this->assertSame(30, (int) $rows['bbbbbb']['time_spent'], 'The ping grows the new pageview');
    }

    public function testHeartbeatCommittedAfterTheTransactionsSnapshotStillKeepsItsRowFromBeingRaised()
    {
        // In a bulk request, the lookup reads the snapshot the transaction took with an earlier
        // request, so it does not see a heartbeat another worker committed since. The UPDATE does.
        $this->trackPageA();
        $table = Common::prefixTable('log_page_view_time');
        $idVisit = (int) Db::fetchOne('SELECT idvisit FROM ' . Common::prefixTable('log_visit'));

        $db = Tracker::getDatabase();
        $transactionId = $db->beginTransaction();
        try {
            $db->fetchAll("SELECT idpageviewtime FROM `$table`");
            Db::query("UPDATE `$table` SET time_spent = 14, has_heartbeat = 1 WHERE idpageview = 'aaaaaa'");

            $writer = new PageViewTimeWriter();
            $visit = new VisitProperties(['idvisit' => $idVisit]);
            $writer->write($this->makeAction(Action::TYPE_PAGE_URL, 999), $visit, $this->makeRequest('bbbbbb', 300));
            $db->commit($transactionId);
        } finally {
            Tracker::disconnectCachedDbConnection();
        }

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(14, (int) $rows['aaaaaa']['time_spent']);
    }

    public function testTheFirstHitOfANewVisitDoesNotLookForARowToUpdate()
    {
        // Only a visit's first hit is flagged as new, and that visit has no earlier row, so it
        // should not spend a query looking for one. Each hit below starts its own visit.
        $pageView = $this->createMock(Action::class);
        $pageView->method('getActionType')->willReturn(Action::TYPE_PAGE_URL);
        $pageView->method('getIdLinkVisitAction')->willReturn(999);

        $event = $this->createMock(Action::class);
        $event->method('getActionType')->willReturn(Action::TYPE_EVENT);
        $event->method('getIdLinkVisitAction')->willReturn(1000);

        $writer = new PageViewTimeWriter();

        $selectsBefore = $this->countTrackerSelects();
        $writer->write($pageView, new VisitProperties(['idvisit' => 1]), $this->makeRequest('aaaaaa', 0, isNewVisit: true));
        $writer->write($event, new VisitProperties(['idvisit' => 2]), $this->makeRequest('', 0, isNewVisit: true));
        $writer->write($event, new VisitProperties(['idvisit' => 3]), $this->makeRequest('bbbbbb', 0, isNewVisit: true));
        $this->assertSame(0, $this->countTrackerSelects() - $selectsBefore, 'The first hit of a new visit queries nothing');

        $writer->write($event, new VisitProperties(['idvisit' => 1]), $this->makeRequest('', 20));
        $this->assertSame(1, $this->countTrackerSelects() - $selectsBefore, 'A later hit still closes the previous pageview');
        $this->assertSame(20, (int) $this->fetchRowsByPvId()['aaaaaa']['time_spent']);
    }

    public function testAHitThatWouldNotChangeTheTimeSendsNoUpdate()
    {
        $writer = new PageViewTimeWriter();
        $visit = new VisitProperties(['idvisit' => 1]);
        $event = $this->makeAction(Action::TYPE_EVENT, 1000);

        $writer->write($this->makeAction(Action::TYPE_PAGE_URL, 999), $visit, $this->makeRequest('aaaaaa', 0, isNewVisit: true));

        $updatesBefore = $this->countTrackerUpdates();
        $writer->write($event, $visit, $this->makeRequest('aaaaaa', 20));
        $this->assertSame(1, $this->countTrackerUpdates() - $updatesBefore, 'The first hit after the pageview grows the row');

        $writer->write($event, $visit, $this->makeRequest('aaaaaa', 20));
        $writer->write($event, $visit, $this->makeRequest('aaaaaa', 10));
        $writer->write($event, $visit, $this->makeRequest('', 20));
        $this->assertSame(1, $this->countTrackerUpdates() - $updatesBefore, 'Same-second and out-of-order hits change nothing');
        $this->assertSame(20, (int) $this->fetchRowsByPvId()['aaaaaa']['time_spent']);

        $writer->write($event, $visit, $this->makeRequest('aaaaaa', 30));
        $writer->write($event, $visit, $this->makeRequest('', 45));
        $this->assertSame(3, $this->countTrackerUpdates() - $updatesBefore, 'Later hits still grow the row');
        $this->assertSame(45, (int) $this->fetchRowsByPvId()['aaaaaa']['time_spent']);
    }

    public function testAHeartbeatThatWouldNotChangeTheTimeStillMarksTheRowAndTheNextPageviewSendsNoUpdate()
    {
        $writer = new PageViewTimeWriter();
        $visit = new VisitProperties(['idvisit' => 1]);

        $writer->write($this->makeAction(Action::TYPE_PAGE_URL, 999), $visit, $this->makeRequest('aaaaaa', 0, isNewVisit: true));
        $writer->write($this->makeAction(Action::TYPE_EVENT, 1000), $visit, $this->makeRequest('aaaaaa', 14));

        $updatesBefore = $this->countTrackerUpdates();
        $writer->write(null, $visit, $this->makeHeartbeatRequest('aaaaaa', 14));
        $writer->write(null, $visit, $this->makeHeartbeatRequest('aaaaaa', 14));
        $this->assertSame(1, $this->countTrackerUpdates() - $updatesBefore, 'Only the first heartbeat marks the row');

        $writer->write($this->makeAction(Action::TYPE_PAGE_URL, 1001), $visit, $this->makeRequest('bbbbbb', 300));
        $this->assertSame(1, $this->countTrackerUpdates() - $updatesBefore, 'The next pageview leaves the heartbeat row');

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(14, (int) $rows['aaaaaa']['time_spent']);
        $this->assertSame(1, (int) $rows['aaaaaa']['has_heartbeat']);
    }

    public function testAHitForARowAtTheCapSendsNoUpdate()
    {
        $config = Config::getInstance();
        $tracker = $config->Tracker;
        $tracker['visit_standard_length'] = 60;
        $config->Tracker = $tracker;

        $writer = new PageViewTimeWriter();
        $visit = new VisitProperties(['idvisit' => 1]);
        $event = $this->makeAction(Action::TYPE_EVENT, 1000);

        $writer->write($this->makeAction(Action::TYPE_PAGE_URL, 999), $visit, $this->makeRequest('aaaaaa', 0, isNewVisit: true));

        $updatesBefore = $this->countTrackerUpdates();
        $writer->write($event, $visit, $this->makeRequest('aaaaaa', 300));
        $writer->write($event, $visit, $this->makeRequest('aaaaaa', 400));
        $writer->write($event, $visit, $this->makeRequest('', 500));

        $this->assertSame(1, $this->countTrackerUpdates() - $updatesBefore, 'Only the hit that reaches the cap writes');
        $this->assertSame(60, (int) $this->fetchRowsByPvId()['aaaaaa']['time_spent']);
    }

    public function testAHitThatWouldNotChangeTheTimeSendsNoUpdateInsideATransaction()
    {
        // Each hit locks the visit first here, and the lookup reads the transaction's own writes.
        $pageView = $this->trackPageViewAndMakeTheNextOne();
        $idVisit = (int) Db::fetchOne('SELECT idvisit FROM ' . Common::prefixTable('log_visit'));
        $visit = new VisitProperties(['idvisit' => $idVisit]);
        $event = $this->makeAction(Action::TYPE_EVENT, 1000);

        $db = Tracker::getDatabase();
        $transactionId = $db->beginTransaction();
        try {
            $writer = new PageViewTimeWriter();
            $updatesBefore = $this->countTrackerUpdates();

            $writer->write($pageView, $visit, $this->makeRequest('bbbbbb', 20));
            $writer->write($event, $visit, $this->makeRequest('bbbbbb', 50));
            $this->assertSame(2, $this->countTrackerUpdates() - $updatesBefore, 'One closes the first page, one grows the second');

            $writer->write($event, $visit, $this->makeRequest('bbbbbb', 50));
            $writer->write($event, $visit, $this->makeRequest('bbbbbb', 40));
            $writer->write($event, $visit, $this->makeRequest('', 50));
            $this->assertSame(2, $this->countTrackerUpdates() - $updatesBefore, 'Same-second and out-of-order hits change nothing');

            $db->commit($transactionId);
        } finally {
            Tracker::disconnectCachedDbConnection();
        }

        $rows = $this->fetchRowsByPvId();
        $this->assertSame(20, (int) $rows['aaaaaa']['time_spent']);
        $this->assertSame(30, (int) $rows['bbbbbb']['time_spent']);
    }

    public function testAHitOnALongVisitReadsOneRowToFindTheOneItUpdates()
    {
        // 300 pageviews in one visit, one per second. Finding the newest must not read or sort them all.
        $table = Common::prefixTable('log_page_view_time');
        $values = [];
        for ($i = 1; $i <= 300; $i++) {
            $values[] = sprintf("(1, 1, %d, 'p%05d', 1, 2, '%s', 1)", $i, $i, $this->offset($this->baseTime, $i));
        }
        Db::exec("INSERT INTO `$table` (idsite, idvisit, idlink_va, idpageview, idaction_url, idaction_name, server_time, time_spent)
                  VALUES " . implode(', ', $values));

        $writer = new PageViewTimeWriter();
        $visit = new VisitProperties(['idvisit' => 1]);
        $event = $this->makeAction(Action::TYPE_EVENT, 1000);

        $readBefore = $this->countTrackerRowsRead();
        $writer->write($event, $visit, $this->makeRequest('', 310));
        $this->assertLessThan(10, $this->countTrackerRowsRead() - $readBefore, 'Closing the latest page reads the newest row only');

        $readBefore = $this->countTrackerRowsRead();
        $writer->write($event, $visit, $this->makeRequest('p00300', 320));
        $this->assertLessThan(10, $this->countTrackerRowsRead() - $readBefore, "A hit for the latest page's pv_id reads the newest row only");

        $this->assertSame(20, (int) $this->fetchRowsByPvId()['p00300']['time_spent']);
        $this->assertSame(1, (int) $this->fetchRowsByPvId()['p00299']['time_spent']);
    }

    public function testAHitOnAShortVisitFindsItsRowWithoutSorting()
    {
        // On a visit of a few rows the optimiser prefers another index that starts with idvisit and sorts
        // the rows it finds. The index both lookups name gives them in server_time order.
        $table = Common::prefixTable('log_page_view_time');
        Db::exec("INSERT INTO `$table` (idsite, idvisit, idlink_va, idpageview, idaction_url, idaction_name, server_time, time_spent)
                  VALUES (1, 1, 1, 'aaaaaa', 1, 2, '" . $this->offset($this->baseTime, 1) . "', 1),
                         (1, 1, 2, 'bbbbbb', 3, 4, '" . $this->offset($this->baseTime, 2) . "', 1),
                         (1, 1, 3, 'cccccc', 5, 6, '" . $this->offset($this->baseTime, 3) . "', 1)");
        // the optimiser only makes that choice once the table holds other visits and its statistics know of them
        $otherVisits = [];
        for ($idVisit = 2; $idVisit <= 300; $idVisit++) {
            $otherVisits[] = sprintf("(1, %d, %d, 'zzzzzz', 1, 2, '%s', 1)", $idVisit, $idVisit + 10, $this->baseTime);
        }
        Db::exec("INSERT INTO `$table` (idsite, idvisit, idlink_va, idpageview, idaction_url, idaction_name, server_time, time_spent)
                  VALUES " . implode(', ', $otherVisits));
        Db::query("ANALYZE TABLE `$table`");

        $writer = new PageViewTimeWriter();
        $visit = new VisitProperties(['idvisit' => 1]);
        $event = $this->makeAction(Action::TYPE_EVENT, 1000);

        $sortedBefore = $this->countTrackerRowsSorted();
        $writer->write($event, $visit, $this->makeRequest('', 10));
        $this->assertSame(0, $this->countTrackerRowsSorted() - $sortedBefore, 'Closing the latest page sorts nothing');

        $sortedBefore = $this->countTrackerRowsSorted();
        $writer->write($event, $visit, $this->makeRequest('cccccc', 20));
        $this->assertSame(0, $this->countTrackerRowsSorted() - $sortedBefore, "A hit for a page's pv_id sorts nothing");

        $this->assertSame(20 - 3, (int) $this->fetchRowsByPvId()['cccccc']['time_spent']);
    }

    public function testHitWithoutPvIdAfterTwoPageViewsOfOneSecondClosesTheLaterRow()
    {
        // Two rows of one second tie on server_time, and the lookup of the latest row breaks the
        // tie by idpageviewtime. The row tracked last has to win on every database engine.
        $writer = new PageViewTimeWriter();
        $visit = new VisitProperties(['idvisit' => 1]);

        $writer->write($this->makeAction(Action::TYPE_PAGE_URL, 998), $visit, $this->makeRequest('aaaaaa', 0, isNewVisit: true));
        $writer->write($this->makeAction(Action::TYPE_PAGE_URL, 999), $visit, $this->makeRequest('bbbbbb', 0));
        $writer->write($this->makeAction(Action::TYPE_EVENT, 1000), $visit, $this->makeRequest('', 20));

        $rows = $this->fetchRowsByPvId();
        $this->assertSame($rows['aaaaaa']['server_time'], $rows['bbbbbb']['server_time']);
        $this->assertSame(0, (int) $rows['aaaaaa']['time_spent'], 'The first pageview stays as it was');
        $this->assertSame(20, (int) $rows['bbbbbb']['time_spent'], 'The later pageview gets the time');
    }

    public function testWritesTheSameRowsBeforeTheUpdateConvertedTheTable()
    {
        // New code runs against the Matomo 6.0 table until core:update has finished.
        $table = Common::prefixTable('log_page_view_time');
        Db::exec("DROP TABLE `$table`");
        Db::exec("CREATE TABLE `$table` (
            idpageviewtime BIGINT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            idsite INTEGER(10) UNSIGNED NOT NULL,
            idvisit BIGINT(10) UNSIGNED NOT NULL,
            idlink_va BIGINT(10) UNSIGNED NOT NULL,
            idpageview CHAR(6) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
            idaction_url INTEGER(10) UNSIGNED NULL DEFAULT NULL,
            idaction_name INTEGER(10) UNSIGNED NULL DEFAULT NULL,
            server_time DATETIME NOT NULL,
            time_spent INTEGER(10) UNSIGNED NOT NULL DEFAULT 0,
              PRIMARY KEY(idpageviewtime),
              UNIQUE KEY unique_idvisit_idlink_va (idvisit, idlink_va),
              INDEX index_idvisit_idpageview (idvisit, idpageview),
              INDEX index_idvisit_server_time (idvisit, server_time),
              INDEX index_idsite_server_time (idsite, server_time),
              INDEX index_idvisit_idaction_url_time (idvisit, idaction_url, time_spent),
              INDEX index_idvisit_idaction_name_time (idvisit, idaction_name, time_spent)
            )");

        try {
            $writer = new PageViewTimeWriter();
            $visit = new VisitProperties(['idvisit' => 1]);
            $event = $this->makeAction(Action::TYPE_EVENT, 1000);

            $writer->write($this->makeAction(Action::TYPE_PAGE_URL, 998), $visit, $this->makeRequest('aaaaaa', 0, isNewVisit: true));
            $writer->write($this->makeAction(Action::TYPE_PAGE_URL, 999), $visit, $this->makeRequest('bbbbbb', 20));
            // a retried request must not add a second row
            $writer->write($this->makeAction(Action::TYPE_PAGE_URL, 999), $visit, $this->makeRequest('bbbbbb', 20));
            $writer->write($event, $visit, $this->makeRequest('bbbbbb', 50));
            $writer->write($event, $visit, $this->makeRequest('', 65));

            $rows = $this->fetchRowsByPvId();
            $this->assertCount(2, $this->fetchPageViewTimeRows());
            $this->assertSame(20, (int) $rows['aaaaaa']['time_spent']);
            $this->assertSame(45, (int) $rows['bbbbbb']['time_spent']);
        } finally {
            Db::exec("DROP TABLE `$table`");
            Db::exec(DbHelper::getTableCreateSql('log_page_view_time'));
        }
    }

    public function testHeartbeatsAreWrittenLikePingsUntilTheUpdateAddedTheHeartbeatColumn()
    {
        $table = Common::prefixTable('log_page_view_time');
        Db::exec("ALTER TABLE `$table` DROP COLUMN has_heartbeat");
        Cache::deleteTrackerCache();

        try {
            $writer = new PageViewTimeWriter();
            $visit = new VisitProperties(['idvisit' => 1]);

            $writer->write($this->makeAction(Action::TYPE_PAGE_URL, 999), $visit, $this->makeRequest('aaaaaa', 0, isNewVisit: true));
            $writer->write(null, $visit, $this->makeHeartbeatRequest('aaaaaa', 14));
            $writer->write($this->makeAction(Action::TYPE_PAGE_URL, 1000), $visit, $this->makeRequest('bbbbbb', 300));

            $rows = $this->fetchRowsByPvId();
            $this->assertSame(300, (int) $rows['aaaaaa']['time_spent']);
        } finally {
            Db::exec("ALTER TABLE `$table` ADD COLUMN has_heartbeat TINYINT(1) UNSIGNED NOT NULL DEFAULT 0");
            Cache::deleteTrackerCache();
        }
    }

    public function testTheTrackerCacheSaysWhetherTheHeartbeatColumnExists()
    {
        $table = Common::prefixTable('log_page_view_time');
        try {
            $this->assertTrue($this->rebuildTrackerCacheGeneral()[PageViewTimeWriter::CACHE_KEY_HAS_HEARTBEAT_COLUMN]);

            Db::exec("ALTER TABLE `$table` DROP COLUMN has_heartbeat");
            $this->assertFalse($this->rebuildTrackerCacheGeneral()[PageViewTimeWriter::CACHE_KEY_HAS_HEARTBEAT_COLUMN]);

            Db::exec("RENAME TABLE `$table` TO `{$table}_moved`");
            $this->assertFalse($this->rebuildTrackerCacheGeneral()[PageViewTimeWriter::CACHE_KEY_HAS_HEARTBEAT_COLUMN]);
        } finally {
            if (DbHelper::tableExists("{$table}_moved")) {
                $this->restorePageViewTimeTable();
            }
            if (!array_key_exists('has_heartbeat', DbHelper::getTableColumns($table))) {
                Db::exec("ALTER TABLE `$table` ADD COLUMN has_heartbeat TINYINT(1) UNSIGNED NOT NULL DEFAULT 0");
            }
            Tracker::disconnectCachedDbConnection();
            Cache::deleteTrackerCache();
        }
    }

    public function testADatabaseErrorIsNotReadAsAMissingHeartbeatColumn()
    {
        // Only a missing table means no column. Anything else, e.g. a lost connection, has to fail
        // the cache rebuild, or heartbeats would be written as plain pings until the cache expires.
        $realDb = Db::get();
        $db = $this->createMock(get_class($realDb));
        $db->method('fetchAll')->willThrowException(new \Exception('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', 2006));
        $db->method('isErrNo')->willReturnCallback(function ($e, $errno) use ($realDb) {
            return $realDb->isErrNo($e, $errno);
        });

        Db::setDatabaseObject($db);
        try {
            $this->expectExceptionMessage('MySQL server has gone away');
            PageViewTimeWriter::hasHeartbeatColumn();
        } finally {
            Db::setDatabaseObject($realDb);
        }
    }

    public function testWriterErrorInsideATrackerTransactionFailsTheBatch()
    {
        // The error may have rolled back the whole transaction (e.g. a deadlock), so carrying on
        // would save the rest of the batch on its own. It has to reach the bulk handler instead.
        $idVisit = $this->trackVisitThenRemovePageViewTimeTable();

        $db = Tracker::getDatabase();
        $transactionId = $db->beginTransaction();
        $error = null;
        try {
            (new ActionsRequestProcessor())->recordLogs(new VisitProperties(['idvisit' => $idVisit]), $this->makeRequest('bbbbbb', 20));
        } catch (\Exception $e) {
            $error = $e;
        } finally {
            $db->rollBack($transactionId);
            $this->restorePageViewTimeTable();
        }

        $this->assertNotNull($error, 'The writer error should reach the caller inside a transaction');
        $this->assertStringContainsString('log_page_view_time', $error->getMessage());
    }

    public function testWriterErrorOutsideATransactionIsOnlyLogged()
    {
        // A single request has nothing to roll back, so a missing table (e.g. core:update not
        // run yet after a deploy) must not stop the visit from being recorded.
        $idVisit = $this->trackVisitThenRemovePageViewTimeTable();

        try {
            (new ActionsRequestProcessor())->recordLogs(new VisitProperties(['idvisit' => $idVisit]), $this->makeRequest('bbbbbb', 20));
        } finally {
            $this->restorePageViewTimeTable();
        }

        $this->assertSame(['aaaaaa'], array_keys($this->fetchRowsByPvId()), 'Only the row tracked before the table went missing');
    }

    private function trackVisitThenRemovePageViewTimeTable(): int
    {
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('aaaaaa');
        $tracker->setUrl('https://example.org/page-a');
        Fixture::checkResponse($tracker->doTrackPageView('Page A'));

        // Renamed before the transaction starts: DDL inside one would commit it.
        $table = Common::prefixTable('log_page_view_time');
        Db::exec("RENAME TABLE `$table` TO `{$table}_moved`");

        return (int) Db::fetchOne('SELECT idvisit FROM ' . Common::prefixTable('log_visit'));
    }

    /**
     * Built like a tracking request does, on the tracker's own connection.
     */
    private function rebuildTrackerCacheGeneral(): array
    {
        Cache::deleteTrackerCache();
        $GLOBALS['PIWIK_TRACKER_MODE'] = true;
        try {
            return Cache::getCacheGeneral();
        } finally {
            unset($GLOBALS['PIWIK_TRACKER_MODE']);
        }
    }

    private function restorePageViewTimeTable(): void
    {
        Tracker::disconnectCachedDbConnection();
        $table = Common::prefixTable('log_page_view_time');
        Db::exec("RENAME TABLE `{$table}_moved` TO `$table`");
    }

    private function makeRequest(string $pvId, int $secondsAfterBase, bool $isNewVisit = false): Request
    {
        $request = new Request(['idsite' => 1, 'pv_id' => $pvId]);
        $request->setCurrentTimestamp(strtotime($this->baseTime) + $secondsAfterBase);
        $request->setMetadata('CoreHome', 'isNewVisit', $isNewVisit);
        return $request;
    }

    private function makeHeartbeatRequest(string $pvId, int $secondsAfterBase): Request
    {
        $request = $this->makeRequest($pvId, $secondsAfterBase);
        $request->setParam('ping', 1);
        $request->setParam('hb', 1);
        return $request;
    }

    private function makeAction(int $type, int $idLinkVisitAction): Action
    {
        $action = $this->createMock(Action::class);
        $action->method('getActionType')->willReturn($type);
        $action->method('getIdLinkVisitAction')->willReturn($idLinkVisitAction);
        return $action;
    }

    /**
     * Tracks the first pageview of a visit through the tracker and returns a second one for the writer.
     */
    private function trackPageViewAndMakeTheNextOne(): Action
    {
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('aaaaaa');
        $tracker->setUrl('https://example.org/page-a');
        Fixture::checkResponse($tracker->doTrackPageView('Page A'));

        return $this->makeAction(Action::TYPE_PAGE_URL, 999);
    }

    /**
     * Rows the tracker connection read through an index or sorted so far.
     */
    private function countTrackerRowsRead(): int
    {
        $rows = Tracker::getDatabase()->fetchAll(
            "SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_key', 'Handler_read_next', 'Handler_read_prev', 'Sort_rows')"
        );

        return (int) array_sum(array_column($rows, 'Value'));
    }

    private function countTrackerRowsSorted(): int
    {
        return (int) Tracker::getDatabase()->fetchRow("SHOW SESSION STATUS LIKE 'Sort_rows'")['Value'];
    }

    private function countTrackerSelects(): int
    {
        return (int) Tracker::getDatabase()->fetchRow("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
    }

    private function countTrackerUpdates(): int
    {
        return (int) Tracker::getDatabase()->fetchRow("SHOW SESSION STATUS LIKE 'Com_update'")['Value'];
    }

    private function trackPageA(): \MatomoTracker
    {
        $tracker = $this->getTracker($this->baseTime);
        $tracker->setPageviewId('aaaaaa');
        $tracker->setUrl('https://example.org/page-a');
        Fixture::checkResponse($tracker->doTrackPageView('Page A'));

        return $tracker;
    }

    private function trackPageB(\MatomoTracker $tracker, int $secondsAfterBase): void
    {
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, $secondsAfterBase));
        $tracker->setPageviewId('bbbbbb');
        $tracker->setUrl('https://example.org/page-b');
        Fixture::checkResponse($tracker->doTrackPageView('Page B'));
    }

    private function trackPing(\MatomoTracker $tracker, int $secondsAfterBase, bool $isHeartbeat): void
    {
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, $secondsAfterBase));
        $tracker->setDebugStringAppend($isHeartbeat ? '&ping=1&hb=1' : '&ping=1');
        Fixture::checkResponse($tracker->doTrackPageView('Page A'));
        $tracker->setDebugStringAppend('');
    }

    private function trackEvent(\MatomoTracker $tracker, int $secondsAfterBase): void
    {
        $tracker->setForceVisitDateTime($this->offset($this->baseTime, $secondsAfterBase));
        Fixture::checkResponse($tracker->doTrackEvent('Engagement', 'scroll'));
    }

    private function getTracker(string $timestamp): \MatomoTracker
    {
        $tracker = Fixture::getTracker(1, $timestamp, $defaultInit = true, $useLocalTracker = true);
        $tracker->setTokenAuth(Fixture::getTokenAuth());
        return $tracker;
    }

    private function offset(string $datetime, int $seconds): string
    {
        return date('Y-m-d H:i:s', strtotime($datetime) + $seconds);
    }

    private function fetchPageViewTimeRows(): array
    {
        return Db::fetchAll(
            // All columns, so it also reads the table as it was before core:update added has_heartbeat.
            'SELECT *
             FROM ' . Common::prefixTable('log_page_view_time') . '
             ORDER BY idpageviewtime ASC'
        );
    }

    private function fetchRowsByPvId(): array
    {
        $out = [];
        foreach ($this->fetchPageViewTimeRows() as $row) {
            $out[$row['idpageview']] = $row;
        }
        return $out;
    }
}
