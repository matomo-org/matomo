<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Actions\Tracker;

use Piwik\Common;
use Piwik\Config;
use Piwik\Db;
use Piwik\Tracker;
use Piwik\Tracker\Action;
use Piwik\Tracker\Request;
use Piwik\Tracker\TrackerConfig;
use Piwik\Tracker\Visit\VisitProperties;
use Piwik\Updater\Migration\Db as MigrationDb;

/**
 * Writes accurate per-pageview time-spent rows to log_page_view_time.
 *
 * Writes per tracked hit, each to a single row found by its primary key:
 *  - Pageview or site search: one INSERT, then one UPDATE of the visit's previous row. A new
 *    visit's first hit has no previous row and only inserts.
 *  - Any other hit that carries a `pv_id` (event, content, download, outlink, heartbeat): one
 *    UPDATE of that pageview's row.
 *  - Any other hit without a `pv_id`: one UPDATE of the visit's latest row. A ping, ecommerce
 *    or manual goal hit without a `pv_id` writes nothing.
 * An UPDATE that would leave time_spent as it is, e.g. a second hit in the same second or a
 * row already at the cap, is not sent, unless a heartbeat ping has to mark the row.
 *
 * Attribution is per tab while the browser supplies `pv_id`. Without one, a hit closes the
 * most recent row in the visit instead, which is also the row the legacy path credits. With
 * two tabs open that most-recent row may belong to the other tab, so treat multi-tab
 * attribution as reasonable rather than exact.
 *
 * Accepted residual inaccuracies (deliberate, do not "fix" without revisiting the design):
 *  - Cross-midnight visits, only reachable with `create_new_visit_after_midnight = 0`: a
 *    day-2 hit can close a day-1 row after day 1 was archived, leaving that archive stale.
 *    Core accepts the same staleness for visit metrics under that setting, and invalidating
 *    here would re-archive yesterday every day.
 *  - Partial failure: if this writer's INSERT fails while the hit's log_link_visit_action
 *    INSERT succeeded, a later hit grows the previous row across the gap while the legacy
 *    path still credits the missing action, overcounting that interval once. Only the INSERT
 *    does this; a failed close leaves the row as it was, so the legacy value covers the rest
 *    unless an earlier hit already grew the row, which then suppresses it.
 *  - Concurrent batches for one visit: inside a bulk or queued-tracking transaction, the rows
 *    to update are found with a plain read, which sees the transaction's REPEATABLE READ
 *    snapshot. A pageview another batch committed for the same visit after that snapshot is
 *    missed, so the older row is closed across it and overcounted. Likewise a hit for a pv_id
 *    whose row another batch committed after that snapshot updates nothing, and only a later
 *    hit for that pv_id catches up. QueuedTracking routes a
 *    visitor to a single queue, so this mostly takes concurrent log imports, and core already
 *    reads log_visit the same way when it recognises the visit.
 *  - Heartbeat rows: once a heartbeat ping (`ping=1&hb=1`, sent when the page loses focus, is
 *    hidden or unloads) has measured a row, a later pageview no longer raises it, because that
 *    pageview may come from another tab long after this one closed. Only hits carrying the
 *    row's own pv_id grow it from then on, including a site search tracked on that page. A
 *    visitor who comes back to the page and navigates before the tracker sends another
 *    heartbeat therefore keeps the last value reported, which is shorter than the time the
 *    tab was open. This includes time spent in an embedded iframe, as focusing one blurs the
 *    page. The JavaScript tracker limits this by sending one more heartbeat for such a page
 *    when it is hidden or unloads, when the next page view is tracked and when its heartbeat
 *    timer is turned off; an older cached tracker or another client that does not do so still
 *    leaves the last value.
 */
class PageViewTimeWriter
{
    public const TABLE = 'log_page_view_time';
    public const CONFIG_KEY = 'record_accurate_page_view_time';
    public const PARAM_PV_TIME = 'pv_time';
    public const DEFAULT_VISIT_STANDARD_LENGTH = 1800;
    public const CACHE_KEY_HAS_HEARTBEAT_COLUMN = 'actions_page_view_time_has_heartbeat';

    /**
     * Read via TrackerConfig so a per-site `[Tracker_N]` section can override it.
     */
    public static function isEnabled(?int $idSite = null): bool
    {
        $value = TrackerConfig::getConfigValue(self::CONFIG_KEY, $idSite);
        return $value === null ? true : (bool) (int) $value;
    }

    /**
     * Bounds one measurement, not a page's reported total: the archiver sums already-capped
     * rows, and the legacy metric it falls back to has never had a per-page bound either.
     */
    private static function getVisitStandardLength(): int
    {
        $value = Config::getInstance()->Tracker['visit_standard_length'] ?? self::DEFAULT_VISIT_STANDARD_LENGTH;
        return (int) $value;
    }

    /**
     * Whether core:update has added has_heartbeat yet. Read once per tracker cache rebuild, see
     * {@see \Piwik\Plugins\Actions\Actions::setTrackerCacheGeneral()}.
     *
     * Runs in tracking requests too, so it only uses fetchAll(), which both tracker adapters
     * implement. A missing table, e.g. before an update from Matomo 5, is reported as no column:
     * failing here would fail every tracking request, as the cache would never be saved. Other
     * errors are thrown, so a lost connection is not cached as no column.
     */
    public static function hasHeartbeatColumn(): bool
    {
        $table = Common::prefixTable(self::TABLE);
        $db = Db::get();
        try {
            return !empty($db->fetchAll("SHOW COLUMNS FROM `$table` LIKE 'has_heartbeat'"));
        } catch (\Exception $e) {
            if ($db->isErrNo($e, MigrationDb::ERROR_CODE_TABLE_NOT_EXISTS)) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * New code can run before core:update has added the column, e.g. right after a deploy. Until
     * then heartbeats are written like any other ping. core:update clears the tracker cache; where it
     * does not (--skip-cache-clear, other servers), the flag is read again after tracker_cache_file_ttl.
     */
    private function isHeartbeatColumnInstalled(): bool
    {
        return !empty(Tracker\Cache::getCacheGeneral()[self::CACHE_KEY_HAS_HEARTBEAT_COLUMN]);
    }

    public function write(?Action $action, VisitProperties $visitProperties, Request $request): void
    {
        $idVisit = (int) $visitProperties->getProperty('idvisit');
        if ($idVisit <= 0) {
            return;
        }

        $idSite = (int) $request->getIdSite();

        // idpageview decides which row a later hit closes, so the whole value has to key it.
        // Truncating first would let pageview-1 and pageview-2 - which a site can set through
        // setPageViewId() - select the same row, and rejecting instead would drop attribution
        // for ids that are merely long, leaving a heartbeat with nothing to credit.
        //
        // So anything the column cannot hold verbatim is keyed by a stable hash of it. The
        // column is CHAR(6) ascii: a non-ASCII byte fails the INSERT under strict SQL mode,
        // and trailing spaces are stripped on comparison, so ids differing only there would
        // collide.
        $rawPvId = (string) $request->getParam('pv_id');
        if ($rawPvId === '') {
            $pvId = null;
        } elseif (preg_match('/^[\x21-\x7e]{1,6}$/D', $rawPvId)) {
            $pvId = $rawPvId;
        } else {
            $pvId = substr(md5($rawPvId), 0, 6);
        }

        $serverTimeSql = date('Y-m-d H:i:s', (int) $request->getCurrentTimestamp());
        $cap = self::getVisitStandardLength();

        if ($action !== null && $this->isRecordableAction($action)) {
            $idLinkVa = (int) $action->getIdLinkVisitAction();
            if ($idLinkVa <= 0) {
                // No log_link_visit_action row, so nothing for the anti-join to key on.
                return;
            }

            $this->lockVisitInTransaction($idVisit, $request);

            // Insert before closing: if the close fails, this row still exists at 0 and the
            // next hit closes it instead of reaching past it, which would count the gap twice.
            // A new visit's first hit has no earlier row, so it skips the close and its lookup.
            $this->insertPageView(
                $idSite,
                $idVisit,
                $idLinkVa,
                $pvId,
                (int) $action->getIdActionUrl(),
                (int) $action->getIdActionName(),
                $serverTimeSql
            );

            if (!$request->getMetadata('CoreHome', 'isNewVisit')) {
                $this->closePreviousPageView($idVisit, $idLinkVa, $serverTimeSql, $cap, $pvId);
            }
            return;
        }

        if ($request->getMetadata('CoreHome', 'isNewVisit')) {
            // A new visit's first hit has no earlier row to close or update.
            return;
        }

        // Non-recorded hit: ping, event, content, outlink, download, page title only, etc.
        // Without pv_id, fall back to closing the most recent row: that is the same page the
        // legacy path credits, since only pageviews and site searches move the visit exit ids.
        if ($pvId === null) {
            if ($action === null || (int) $action->getIdLinkVisitAction() <= 0) {
                // Nothing in log_link_visit_action to align with (ping, ecommerce, manual goal).
                return;
            }

            $this->lockVisitInTransaction($idVisit, $request);
            $this->closePreviousPageView($idVisit, (int) $action->getIdLinkVisitAction(), $serverTimeSql, $cap, null);
            return;
        }

        $this->lockVisitInTransaction($idVisit, $request);
        $clientTimeOnPage = $this->extractClientTimeOnPage($request, $cap);
        $isHeartbeat = $request->getParam('ping') === 1
            && $request->getParam('hb') === 1
            && $this->isHeartbeatColumnInstalled();
        $this->updateTimeSpent($idVisit, $pvId, $serverTimeSql, $cap, $clientTimeOnPage, $isHeartbeat);
    }

    /**
     * Read the optional client-provided time-on-page value from `pv_time` (seconds).
     *
     * When the tracker JS counts focused time itself (e.g. a custom in-page counter) it can send
     * the number directly with each follow-up tracker request (heartbeat / event / etc. — hits
     * that carry the same `pv_id` as the pageview). {@see updateTimeSpent()} then uses it for
     * that hit in place of the server-side `now − server_time` calculation, as long as it is not
     * larger: a client value can lower a hit's measurement but never exceed the time the server
     * saw pass since the pageview. Multiple hits with `pv_time` settle via the same `GREATEST()`
     * rule everything else uses, so a later hit can only grow the recorded time.
     *
     * On a brand-new pageview request the value is ignored — pageview rows are inserted at
     * `time_spent = 0` and only later same-tab hits update them.
     *
     * Because everything settles through `GREATEST()`, a client value can only ever *raise*
     * `time_spent` — it is not an end-to-end override. When the visitor navigates on,
     * {@see closePreviousPageView()} applies the server-side wall-clock difference to the row,
     * which wins whenever it exceeds the client's (necessarily smaller) focused-only count. The
     * same happens on any later same-`pv_id` hit sent without `pv_time`. A smaller focused-only
     * value therefore only survives on rows the server never re-measures: the last page of a
     * visit, single-page visits, abandoned tabs, and rows a heartbeat ping has measured —
     * exactly the rows where the server-side calculation was historically least accurate.
     *
     * Returns null when the param is missing OR non-positive. Zero is treated as "no client
     * override" (not "the user spent 0s here"): a stored `time_spent = 0` is already reserved
     * by the archiver — see ActionReports::archiveDayActionsTime() — as the "not measured yet"
     * sentinel that triggers the last-page fallback to `visit_last_action_time − server_time`.
     * Trusting a client `0` would create a visitor-log vs Actions-report divergence on the last
     * page of a visit. Values above `Tracker.visit_standard_length` are clamped here rather than
     * nulled, and {@see updateTimeSpent()} further caps the value at the time elapsed since the
     * pageview.
     */
    private function extractClientTimeOnPage(Request $request, int $cap): ?int
    {
        // `pv_time` is registered as an int with default -1 in Request::getParam(), so the
        // value we get back is guaranteed to be int. See `core/Tracker/Request.php`.
        $seconds = $request->getParam(self::PARAM_PV_TIME);
        if ($seconds <= 0) {
            return null;
        }
        if ($seconds > $cap) {
            $seconds = $cap;
        }
        return $seconds;
    }

    /**
     * Inside a bulk or queued-tracking transaction, take the visit's row lock before touching
     * this table. The visit update takes the same lock a moment later anyway; taking it first
     * makes concurrent batches for one visit wait their turn instead of deadlocking on rows
     * each locked in an earlier hit. A new visit's row was inserted by this transaction, so it
     * is already locked.
     */
    private function lockVisitInTransaction(int $idVisit, Request $request): void
    {
        $db = Tracker::getDatabase();
        if (!$db->isInTransaction() || $request->getMetadata('CoreHome', 'isNewVisit')) {
            return;
        }

        $db->query('SELECT idvisit FROM `' . Common::prefixTable('log_visit') . '` WHERE idvisit = ? FOR UPDATE', [$idVisit]);
    }

    private function isRecordableAction(Action $action): bool
    {
        $type = (int) $action->getActionType();
        return $type === Action::TYPE_PAGE_URL || $type === Action::TYPE_SITE_SEARCH;
    }

    private function closePreviousPageView(
        int $idVisit,
        int $newIdLinkVa,
        string $serverTimeSql,
        int $cap,
        ?string $pvId
    ): void {
        $table = Common::prefixTable(self::TABLE);
        $db = Tracker::getDatabase();

        // The row this hit just inserted is excluded by idlink_va and by the strict
        // server_time bound. GREATEST() lets out-of-order heartbeats only grow time_spent.
        //
        // A plain read, then an update by primary key. A locking read takes next-key locks that
        // cover the index gap just before this visit's first row, and the neighbouring visit's
        // last entry when the visit has no row yet, e.g. on its first pageview. Another
        // queued-tracking worker may be writing that neighbouring visit, which deadlocks both
        // workers. In a transaction, the visit's log_visit lock still orders hits for the same
        // visit, but the read does not see rows committed after the transaction's snapshot (see
        // the class docblock).
        //
        // Other indexes start with idvisit too, and on a short visit the optimiser prefers one
        // of them and then sorts. The pinned index is read backwards from the newest row and stops
        // at the first match. idpageviewtime can break ties of one second without a sort only
        // because it is the primary key, which InnoDB keeps at the end of every index.
        //
        // $cap is interpolated rather than bound: PDO_MYSQL emulated prepares (the tracker
        // default) send bound ints as strings, and LEAST('1800', 25) compares lexically, so
        // the cap would always win. It is a validated int from Tracker config.
        //
        // A row its own heartbeat has measured is left as it is: this pageview may come from
        // another tab, long after that one was closed. A hit with the row's own pv_id is the
        // exception, e.g. a site search on that page. Without a pv_id the bound null matches nothing.
        // A row still at 0 is raised as well, e.g. when its heartbeat came in the second of its
        // pageview: the reports read 0 as not measured and fill it with this gap anyway.
        // The lookup leaves such a row out of `changes`, so no UPDATE is sent for it. The UPDATE
        // checks it again, because in a transaction the lookup may not see a heartbeat committed
        // after the transaction's snapshot. Before core:update has added has_heartbeat, no row
        // can be marked, so the check is left out.
        $newTimeSpentSql = "LEAST($cap, GREATEST(time_spent, TIMESTAMPDIFF(SECOND, server_time, ?)))";
        $mayRaiseSql = '';
        $mayRaiseBinds = [];
        if ($this->isHeartbeatColumnInstalled()) {
            $mayRaiseSql = ' AND (has_heartbeat = 0 OR time_spent = 0 OR idpageview = ?)';
            $mayRaiseBinds = [$pvId];
        }

        $row = $db->fetch(
            "SELECT idpageviewtime, time_spent <> $newTimeSpentSql$mayRaiseSql AS changes
               FROM `$table` FORCE INDEX (index_idvisit_server_time)
              WHERE idvisit = ?
                AND idlink_va <> ?
                AND server_time < ?
           ORDER BY server_time DESC, idpageviewtime DESC
              LIMIT 1",
            array_merge([$serverTimeSql], $mayRaiseBinds, [$idVisit, $newIdLinkVa, $serverTimeSql])
        );

        $this->setTimeSpentIfItChanges($row, $newTimeSpentSql, [$serverTimeSql], '', $mayRaiseSql, $mayRaiseBinds);
    }

    /**
     * Sends the UPDATE for the row a lookup found, unless the lookup already saw that it would
     * store the value the row has. Tracking only raises time_spent, so a row another transaction
     * raised since the lookup's snapshot can only need the UPDATE less, never more. Anonymising
     * raw data can reset it to 0, and a skipped UPDATE then leaves the anonymised value.
     *
     * @param array<string, mixed>|false $row idpageviewtime and the `changes` flag, or false for no row
     * @param array<int, int|string> $newTimeSpentBinds
     * @param string $extraSetSql more assignments for the UPDATE, starting with a comma
     * @param string $extraWhereSql more conditions for the UPDATE, starting with AND
     * @param array<int, string|null> $extraWhereBinds
     */
    private function setTimeSpentIfItChanges(
        $row,
        string $newTimeSpentSql,
        array $newTimeSpentBinds,
        string $extraSetSql = '',
        string $extraWhereSql = '',
        array $extraWhereBinds = []
    ): void {
        if (empty($row) || empty($row['changes'])) {
            return;
        }

        $table = Common::prefixTable(self::TABLE);

        Tracker::getDatabase()->query(
            "UPDATE `$table` SET time_spent = $newTimeSpentSql$extraSetSql WHERE idpageviewtime = ?$extraWhereSql",
            array_merge($newTimeSpentBinds, [$row['idpageviewtime']], $extraWhereBinds)
        );
    }

    private function insertPageView(
        int $idSite,
        int $idVisit,
        int $idLinkVa,
        ?string $pvId,
        int $idActionUrl,
        int $idActionName,
        string $serverTimeSql
    ): void {
        $table = Common::prefixTable(self::TABLE);
        $db = Tracker::getDatabase();

        // A retried request must not reset time_spent accumulated since the first run, so the
        // upsert refreshes the idaction columns only.
        $sql = "INSERT INTO `$table`
                    (idsite, idvisit, idlink_va, idpageview, idaction_url, idaction_name, server_time, time_spent)
                VALUES (?, ?, ?, ?, ?, ?, ?, 0)
                ON DUPLICATE KEY UPDATE
                    idaction_url  = VALUES(idaction_url),
                    idaction_name = VALUES(idaction_name)";
        $db->query($sql, [
            $idSite,
            $idVisit,
            $idLinkVa,
            $pvId,
            $idActionUrl > 0 ? $idActionUrl : null,
            $idActionName > 0 ? $idActionName : null,
            $serverTimeSql,
        ]);
    }

    private function updateTimeSpent(
        int $idVisit,
        string $pvId,
        string $serverTimeSql,
        int $cap,
        ?int $clientTimeOnPage,
        bool $isHeartbeat
    ): void {
        $table = Common::prefixTable(self::TABLE);
        $db = Tracker::getDatabase();

        // When the client supplied its own time-on-page measurement, e.g. a tracker that counts
        // focused-only time, it can lower this hit's measurement but never exceed the time the
        // server saw pass since the pageview. The archiver treats a row as covering
        // server_time through server_time + time_spent, so a larger client value would credit
        // time that never passed and hide legacy credits that follow it. Both settle through the
        // same LEAST()/GREATEST() rule, so out-of-order or smaller values can't shrink an earlier
        // larger observation.
        //
        // The client value is wrapped in CAST(? AS UNSIGNED) because emulated prepares send
        // bound ints as strings, which would make LEAST()/GREATEST() compare lexically.
        if ($clientTimeOnPage !== null) {
            $newTimeSpentExpr = 'LEAST(CAST(? AS UNSIGNED), TIMESTAMPDIFF(SECOND, server_time, ?))';
            $newTimeSpentBinds = [$clientTimeOnPage, $serverTimeSql];
        } else {
            $newTimeSpentExpr = 'TIMESTAMPDIFF(SECOND, server_time, ?)';
            $newTimeSpentBinds = [$serverTimeSql];
        }

        // A page-view and its site-search hit share one pv_id, so (idvisit, pv_id) can match
        // several rows; the most recent is the active one. Plain read and inlined $cap for the same
        // reasons as closePreviousPageView(). No index holds idpageview, so the pinned one walks
        // the visit's rows newest first and stops at the first with this pv_id. A hit for the
        // page the visitor is on stops after a row or two; one for a pv_id the visit has no row
        // for reads all of the visit's rows.
        $newTimeSpentSql = "LEAST($cap, GREATEST(time_spent, $newTimeSpentExpr))";

        // A heartbeat also marks the row, even when its time stays the same, e.g. a heartbeat in
        // the same second as an event on that page. The flag is never cleared, so the order of
        // later hits does not matter.
        $changesSql = "time_spent <> $newTimeSpentSql";
        $heartbeatSql = '';
        if ($isHeartbeat) {
            $changesSql = "($changesSql OR has_heartbeat = 0)";
            $heartbeatSql = ', has_heartbeat = 1';
        }

        $row = $db->fetch(
            "SELECT idpageviewtime, $changesSql AS changes
               FROM `$table` FORCE INDEX (index_idvisit_server_time)
              WHERE idvisit = ? AND idpageview = ?
           ORDER BY server_time DESC, idpageviewtime DESC
              LIMIT 1",
            array_merge($newTimeSpentBinds, [$idVisit, $pvId])
        );

        $this->setTimeSpentIfItChanges($row, $newTimeSpentSql, $newTimeSpentBinds, $heartbeatSql);
    }
}
