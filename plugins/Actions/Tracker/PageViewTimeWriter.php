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
use Piwik\Tracker;
use Piwik\Tracker\Action;
use Piwik\Tracker\Cache;
use Piwik\Tracker\Request;
use Piwik\Tracker\TrackerConfig;
use Piwik\Tracker\Visit\VisitProperties;

/**
 * Writes accurate per-pageview time-spent rows to log_page_view_time.
 *
 * Writes per tracked hit, each row found by its primary key (idvisit, idlink_va):
 *  - Pageview or site search: its own row is inserted and the visit's previous row updated.
 *    One statement does both, so a request that is not in a transaction already commits once
 *    for them instead of twice. A new visit's first hit has no previous row and only inserts.
 *    While the table still has its Matomo 6.0 layout the two writes are two statements.
 *  - Any other hit that carries a `pv_id` (event, content, download, outlink, heartbeat): one
 *    UPDATE of that pageview's row.
 *  - Any other hit without a `pv_id`: one UPDATE of the visit's latest row. A ping without a
 *    `pv_id` writes nothing.
 * An UPDATE that would leave time_spent as it is, e.g. a second hit in the same second or a
 * row already at the cap, is not sent.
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
 */
class PageViewTimeWriter
{
    public const TABLE = 'log_page_view_time';
    public const CONFIG_KEY = 'record_accurate_page_view_time';
    public const CACHE_KEY_TABLE_IS_CONVERTED = 'log_page_view_time_is_converted';
    public const PARAM_PV_TIME = 'pv_time';
    public const DEFAULT_VISIT_STANDARD_LENGTH = 1800;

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

            // Given the previous row's idlink_va, the same statement also closes that row.
            $insertPageView = function (?int $previousIdLinkVa = null) use ($idSite, $idVisit, $idLinkVa, $pvId, $action, $serverTimeSql, $cap): void {
                $this->insertPageView(
                    $idSite,
                    $idVisit,
                    $idLinkVa,
                    $pvId,
                    (int) $action->getIdActionUrl(),
                    (int) $action->getIdActionName(),
                    $serverTimeSql,
                    $previousIdLinkVa,
                    $cap
                );
            };

            if ($request->getMetadata('CoreHome', 'isNewVisit')) {
                // A new visit's first hit has no earlier row, so it skips the close and its lookup.
                $insertPageView();
                return;
            }

            if (!$this->isTableConverted()) {
                // The statement that does both writes deadlocks on the auto-increment primary key
                // the table has before core:update converted it: it adds the previous row's
                // tuple at the end of that key first, where every other pageview does the same.
                $insertPageView();
                $this->closePreviousPageView($idVisit, $idLinkVa, $serverTimeSql, $cap);
                return;
            }

            $this->insertPageViewAndClosePrevious($insertPageView, $idVisit, $idLinkVa, $serverTimeSql, $cap);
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
            $this->closePreviousPageView($idVisit, (int) $action->getIdLinkVisitAction(), $serverTimeSql, $cap);
            return;
        }

        $this->lockVisitInTransaction($idVisit, $request);
        $clientTimeOnPage = $this->extractClientTimeOnPage($request, $cap);
        $this->updateTimeSpent($idVisit, $pvId, $serverTimeSql, $cap, $clientTimeOnPage);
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
     * visit, single-page visits, and abandoned tabs — exactly the rows where the server-side
     * calculation was historically least accurate.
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

    /**
     * A tracker cache built by older code or before the update finished does not say so. The
     * two statements sent then are right for either layout.
     */
    private function isTableConverted(): bool
    {
        return (Cache::getCacheGeneral()[self::CACHE_KEY_TABLE_IS_CONVERTED] ?? null) === true;
    }

    private function isRecordableAction(Action $action): bool
    {
        $type = (int) $action->getActionType();
        return $type === Action::TYPE_PAGE_URL || $type === Action::TYPE_SITE_SEARCH;
    }

    private function closePreviousPageView(int $idVisit, int $newIdLinkVa, string $serverTimeSql, int $cap): void
    {
        $previous = $this->findPreviousPageView($idVisit, $newIdLinkVa, $serverTimeSql, $cap);

        $this->setTimeSpentIfItChanges($previous, $idVisit, $this->getTimeSpentUntilSql($cap), [$serverTimeSql]);
    }

    /**
     * Records a pageview of a known visit: its own row, and the time the visit's previous row
     * gets now that the visitor has left that page.
     *
     * The previous row is looked up first. When there is nothing to change on it, the INSERT goes
     * alone. Otherwise one statement stores the new row and updates the previous one, so the hit
     * costs this table one commit instead of two and no extra round trip.
     *
     * The new row has to exist whatever happens to the previous one: without it the next hit
     * would reach past this pageview and count the gap twice. So when the lookup or that
     * statement fails, the INSERT is sent on its own before the error is passed on. Inside a
     * bulk or queued-tracking transaction it is not: the error ends the batch.
     */
    private function insertPageViewAndClosePrevious(
        callable $insertPageView,
        int $idVisit,
        int $newIdLinkVa,
        string $serverTimeSql,
        int $cap
    ): void {
        $db = Tracker::getDatabase();

        try {
            $previous = $this->findPreviousPageView($idVisit, $newIdLinkVa, $serverTimeSql, $cap);
        } catch (\Throwable $e) {
            if (!$db->isInTransaction()) {
                $insertPageView();
            }
            throw $e;
        }

        if (empty($previous) || empty($previous['changes'])) {
            $insertPageView();
            return;
        }

        try {
            $insertPageView((int) $previous['idlink_va']);
        } catch (\Throwable $e) {
            if (!$db->isInTransaction()) {
                $insertPageView();
            }
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|false idlink_va and the `changes` flag of the visit's latest row before
     *                                    the given one, or false when there is none
     */
    private function findPreviousPageView(int $idVisit, int $newIdLinkVa, string $serverTimeSql, int $cap)
    {
        $table = Common::prefixTable(self::TABLE);
        $db = Tracker::getDatabase();

        // This hit's own row, when it is already stored, is excluded by idlink_va and by the
        // strict server_time bound. GREATEST() lets out-of-order heartbeats only grow time_spent.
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
        // at the first match. That only works while server_time is the whole ORDER BY: a second
        // sort column makes MySQL read and sort all of the visit's rows first. Rows of one
        // second come back in index order, newest idlink_va first (newest idpageviewtime while
        // the table still has its Matomo 6.0 layout).
        //
        // $cap is interpolated rather than bound: PDO_MYSQL emulated prepares (the tracker
        // default) send bound ints as strings, and LEAST('1800', 25) compares lexically, so
        // the cap would always win. It is a validated int from Tracker config.
        $newTimeSpentSql = $this->getTimeSpentUntilSql($cap);

        return $db->fetch(
            "SELECT idlink_va, time_spent <> $newTimeSpentSql AS changes
               FROM `$table` FORCE INDEX (index_idvisit_server_time)
              WHERE idvisit = ?
                AND idlink_va <> ?
                AND server_time < ?
           ORDER BY server_time DESC
              LIMIT 1",
            [$serverTimeSql, $idVisit, $newIdLinkVa, $serverTimeSql]
        );
    }

    /**
     * The time_spent a row gets when the visitor is known to have left its page at the bound time.
     */
    private function getTimeSpentUntilSql(int $cap): string
    {
        return "LEAST($cap, GREATEST(time_spent, TIMESTAMPDIFF(SECOND, server_time, ?)))";
    }

    /**
     * Sends the UPDATE for the row a lookup found, unless the lookup already saw that it would
     * store the value the row has. time_spent only grows, so a row another transaction raised
     * since the lookup's snapshot can only need the UPDATE less, never more.
     *
     * @param array<string, mixed>|false $row idlink_va and the `changes` flag, or false for no row
     * @param array<int, int|string> $newTimeSpentBinds
     */
    private function setTimeSpentIfItChanges($row, int $idVisit, string $newTimeSpentSql, array $newTimeSpentBinds): void
    {
        if (empty($row) || empty($row['changes'])) {
            return;
        }

        $table = Common::prefixTable(self::TABLE);

        Tracker::getDatabase()->query(
            "UPDATE `$table` SET time_spent = $newTimeSpentSql WHERE idvisit = ? AND idlink_va = ?",
            array_merge($newTimeSpentBinds, [$idVisit, $row['idlink_va']])
        );
    }

    /**
     * Stores the pageview's row. Given $previousIdLinkVa, the same statement also sets the time
     * the visit's previous row gets now that the visitor has left that page.
     */
    private function insertPageView(
        int $idSite,
        int $idVisit,
        int $idLinkVa,
        ?string $pvId,
        int $idActionUrl,
        int $idActionName,
        string $serverTimeSql,
        ?int $previousIdLinkVa,
        int $cap
    ): void {
        $table = Common::prefixTable(self::TABLE);
        $db = Tracker::getDatabase();

        $newRowBinds = [
            $idSite,
            $idVisit,
            $idLinkVa,
            $pvId,
            $idActionUrl > 0 ? $idActionUrl : null,
            $idActionName > 0 ? $idActionName : null,
            $serverTimeSql,
        ];

        if ($previousIdLinkVa === null) {
            // A retried request must not reset time_spent accumulated since the first run, so the
            // upsert refreshes the idaction columns only.
            $sql = "INSERT INTO `$table`
                        (idsite, idvisit, idlink_va, idpageview, idaction_url, idaction_name, server_time, time_spent)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 0)
                    ON DUPLICATE KEY UPDATE
                        idaction_url  = VALUES(idaction_url),
                        idaction_name = VALUES(idaction_name)";
            $db->query($sql, $newRowBinds);
            return;
        }

        // The first tuple only names the previous row. That row exists, so the tuple runs into
        // its key and becomes the UPDATE of its time_spent; VALUES(server_time) is this hit's
        // time. The second tuple is the new row, upserted as above. The previous row comes
        // first: it is the older row unless hits were processed out of order, and statements
        // that go through many of a visit's rows, like the ones that anonymise or delete
        // visits, lock the older row first too.
        $newTimeSpentSql = str_replace('?', 'VALUES(server_time)', $this->getTimeSpentUntilSql($cap));
        $sql = "INSERT INTO `$table`
                    (idsite, idvisit, idlink_va, idpageview, idaction_url, idaction_name, server_time, time_spent)
                VALUES (?, ?, ?, NULL, NULL, NULL, ?, 0),
                       (?, ?, ?, ?, ?, ?, ?, 0)
                ON DUPLICATE KEY UPDATE
                    time_spent    = IF(idlink_va = ?, $newTimeSpentSql, time_spent),
                    idaction_url  = IF(idlink_va = ?, idaction_url, VALUES(idaction_url)),
                    idaction_name = IF(idlink_va = ?, idaction_name, VALUES(idaction_name))";
        $result = $db->query($sql, array_merge(
            [$idSite, $idVisit, $previousIdLinkVa, $serverTimeSql],
            $newRowBinds,
            [$previousIdLinkVa, $previousIdLinkVa, $previousIdLinkVa]
        ));

        // The changed previous row counts 2 and the inserted new row 1. Less can mean the
        // previous row was deleted after the lookup, and its tuple was then inserted as a row.
        // Only such a row has that key together with this hit's time: the lookup takes earlier
        // rows only.
        if ($db->rowCount($result) < 3) {
            $db->query(
                "DELETE FROM `$table`
                  WHERE idvisit = ? AND idlink_va = ? AND server_time = ?
                    AND idpageview IS NULL AND idaction_url IS NULL AND idaction_name IS NULL",
                [$idVisit, $previousIdLinkVa, $serverTimeSql]
            );
        }
    }

    private function updateTimeSpent(
        int $idVisit,
        string $pvId,
        string $serverTimeSql,
        int $cap,
        ?int $clientTimeOnPage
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
        // reasons as findPreviousPageView(). No index holds idpageview, so the pinned one walks
        // the visit's rows newest first and stops at the first with this pv_id. A hit for the
        // page the visitor is on stops after a row or two; one for a pv_id the visit has no row
        // for reads all of the visit's rows.
        $newTimeSpentSql = "LEAST($cap, GREATEST(time_spent, $newTimeSpentExpr))";

        $row = $db->fetch(
            "SELECT idlink_va, time_spent <> $newTimeSpentSql AS changes
               FROM `$table` FORCE INDEX (index_idvisit_server_time)
              WHERE idvisit = ? AND idpageview = ?
           ORDER BY server_time DESC
              LIMIT 1",
            array_merge($newTimeSpentBinds, [$idVisit, $pvId])
        );

        $this->setTimeSpentIfItChanges($row, $idVisit, $newTimeSpentSql, $newTimeSpentBinds);
    }
}
