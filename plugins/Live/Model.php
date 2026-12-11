<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Live;

use Exception;
use Piwik\API\Request;
use Piwik\Common;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Period;
use Piwik\Period\Range;
use Piwik\Piwik;
use Piwik\Plugins\CoreHome\Columns\Consent;
use Piwik\Plugins\Live\Exception\MaxExecutionTimeExceededException;
use Piwik\Segment;
use Piwik\Site;
use Piwik\Updater\Migration\Db as DbMigration;

class Model
{
    /**
     * @internal for tests only
     */
    public $queryAndWhereSleepTestsOnly = false;

    /**
     * @see withoutConsentFilter()
     */
    private bool $limitToConsentedVisits = true;

    /**
     * @param int|list<int>|string $idSite
     * @param string|false $period
     * @param string|false $date
     * @param string|false $segment
     * @param int $offset
     * @param int $limit
     * @param string|false $visitorId
     * @param int|false $minTimestamp
     * @param string|false $filterSortOrder
     * @param bool $checkforMoreEntries
     * @param string|false $intersectSegment Optional extra segment, intersected with the result at the
     *                                        visit level rather than combined with $segment. Unlike
     *                                        $segment (whose conditions are ANDed and may all match on a
     *                                        single action row), this segment is applied as a subquery on
     *                                        log_visit.idvisit, so a visit is kept only when it also
     *                                        matches this segment on its own. Generic on purpose: any
     *                                        caller needing to further restrict visits by an independent
     *                                        segment can pass one (e.g. the visitor-log row action).
     * @return array
     */
    public function queryLogVisits($idSite, $period, $date, $segment, $offset, $limit, $visitorId, $minTimestamp, $filterSortOrder, $checkforMoreEntries = false, $intersectSegment = false)
    {
        // to check for more entries increase the limit by one, but cut off the last entry before returning the result
        if ((int)$limit > -1 && $checkforMoreEntries) {
            $limit++;
        }

        // If no other filter, only look at the last 24 hours of stats
        if (
            empty($visitorId)
            && empty($limit)
            && empty($offset)
            && empty($period)
            && empty($date)
        ) {
            $period = 'day';
            $date = 'yesterdaySameTime';
        }

        [$dateStart, $dateEnd] = $this->getStartAndEndDate($idSite, $period, $date);

        $queries = $this->splitDatesIntoMultipleQueries($dateStart, $dateEnd, $limit, $offset, $filterSortOrder);

        $foundVisits = array();
        $remainingOffset = $offset;

        foreach ($queries as $queryRange) {
            $updatedLimit = $limit;
            if (!empty($limit) && (int)$limit > -1) {
                $updatedLimit = $limit - count($foundVisits);
                if ($updatedLimit <= 0) {
                    break;
                }
            }

            [$sql, $bind] = $this->makeLogVisitsQueryString($idSite, $queryRange[0], $queryRange[1], $segment, $remainingOffset, $updatedLimit, $visitorId, $minTimestamp, $filterSortOrder, $intersectSegment);
            $visits = $this->executeLogVisitsQuery($sql, $bind, $segment, $dateStart, $dateEnd, $minTimestamp, $limit);

            if (!empty($remainingOffset)) {
                if (empty($visits)) {
                    // No visits returned - need to count total in range to adjust offset
                    $totalInRange = $this->countLogVisitsInRange($idSite, $queryRange[0], $queryRange[1], $segment, $visitorId, $minTimestamp, $intersectSegment);
                    $remainingOffset = max(0, $remainingOffset - $totalInRange);
                    continue;
                } else {
                    // Visits returned - these are already AFTER the offset was applied by SQL
                    // So the offset is now fulfilled
                    $remainingOffset = 0;
                }
            }

            if (!empty($visits)) {
                $foundVisits = array_merge($foundVisits, $visits);
            }

            if ($limit > 0 && count($foundVisits) >= $limit) {
                if (count($foundVisits) > $limit) {
                    $foundVisits = array_slice($foundVisits, 0, $limit);
                }
                break;
            }
        }

        if ($checkforMoreEntries) {
            if (count($foundVisits) == $limit) {
                array_pop($foundVisits);
                return [$foundVisits, true];
            }

            return [$foundVisits, false];
        }

        return $foundVisits;
    }

    /**
     * Count visits in a time range without loading all data into memory
     * Uses SQL COUNT(*) for efficiency
     *
     * @param int|array $idSite
     * @param Date $dateStart
     * @param Date $dateEnd
     * @param string $segment
     * @param string $visitorId
     * @param int $minTimestamp
     * @param string|false $intersectSegment Extra segment intersected at the visit level; see queryLogVisits().
     * @return int
     * @throws Exception
     */
    private function countLogVisitsInRange($idSite, $dateStart, $dateEnd, $segment, $visitorId, $minTimestamp, $intersectSegment = false)
    {
        [$whereClause, $bindIdSites] = $this->getIdSitesWhereClause($idSite);
        [$whereBind, $where] = $this->getWhereClauseAndBind($whereClause, $bindIdSites, $dateStart, $dateEnd, $visitorId, $minTimestamp);

        $segment = new Segment($segment, $idSite, $dateStart, $dateEnd);
        [$whereBind, $where] = $this->addIntersectSegmentFilter($idSite, $dateStart, $dateEnd, $intersectSegment, $whereBind, $where);

        // Use COUNT(*), do not load all data
        $select = "COUNT(*) as count";
        $from = "log_visit";

        if ($segment->isEmpty()) {
            $groupBy = false;
        } else {
            // When segment is used, we need to count distinct visits
            $select = "COUNT(DISTINCT log_visit.idvisit) as count";
            $groupBy = false; // No GROUP BY needed when using COUNT(DISTINCT)
        }

        $query = $segment->getSelectQuery($select, $from, $where, $whereBind, $orderBy = '', $groupBy);

        $query['sql'] = DbHelper::addMaxExecutionTimeHintToQuery($query['sql'], $this->getLiveQueryMaxExecutionTime());

        $readerDb = Db::getReader();
        try {
            $result = $readerDb->fetchOne($query['sql'], $query['bind']);
        } catch (Exception $e) {
            $this->handleMaxExecutionTimeError($readerDb, $e, $segment->getOriginalString(), $dateStart, $dateEnd, $minTimestamp, 0, $query);
            throw $e;
        }

        return (int)$result;
    }

    /**
     * Return the most recent date time of any visit for the given idSite
     * If period / date are provided the method return the most recent date time within that period
     *
     * @param $idSite
     * @param $period
     * @param $date
     * @throws Exception
     */
    public function getMostRecentVisitsDateTime($idSite, $period = null, $date = null): string
    {
        $readerDb = Db::getReader();

        [$where, $bind] = $this->getIdSitesWhereClause($idSite, Common::prefixTable('log_visit'));

        [$dateStart, $dateEnd] = $this->getStartAndEndDate($idSite, $period, $date);

        if (!empty($dateStart)) {
            $where .= ' AND visit_last_action_time >= ?';
            $bind[] = $dateStart;
        }

        if (!empty($dateEnd)) {
            $where .= ' AND visit_last_action_time <= ?';
            $bind[] = $dateEnd;
        }

        $dateTime = $readerDb->fetchOne(sprintf(
            'SELECT visit_last_action_time FROM `%s` WHERE %s ORDER BY visit_last_action_time DESC LIMIT 1',
            Common::prefixTable('log_visit'),
            $where
        ), $bind);

        return $dateTime ?: '';
    }

    private function executeLogVisitsQuery($sql, $bind, $segment, $dateStart, $dateEnd, $minTimestamp, $limit)
    {
        $readerDb = Db::getReader();
        try {
            $visits = $readerDb->fetchAll($sql, $bind);
        } catch (Exception $e) {
            $this->handleMaxExecutionTimeError($readerDb, $e, $segment, $dateStart, $dateEnd, $minTimestamp, $limit, ['sql' => $sql, 'bind' => $bind,]);
            throw $e;
        }
        return $visits;
    }

    /**
     * @param \Piwik\Tracker\Db|\Piwik\Db\AdapterInterface|\Piwik\Db $readerDb
     * @param Exception $e
     * @param $segment
     * @param $dateStart
     * @param $dateEnd
     * @param $minTimestamp
     * @param $limit
     * @param $parameters
     *
     * @throws MaxExecutionTimeExceededException
     */
    public static function handleMaxExecutionTimeError($readerDb, $e, $segment, $dateStart, $dateEnd, $minTimestamp, $limit, $parameters)
    {
        // we also need to check for the 'maximum statement execution time exceeded' text as the query might be
        // aborted at different stages and we can't really know all the possible codes at which it may be aborted etc
        $isMaxExecutionTimeError = $readerDb->isErrNo($e, DbMigration::ERROR_CODE_MAX_EXECUTION_TIME_EXCEEDED_QUERY_INTERRUPTED)
                                   || $readerDb->isErrNo($e, DbMigration::ERROR_CODE_MAX_EXECUTION_TIME_EXCEEDED_SORT_ABORTED)
                                   || $readerDb->isErrNo($e, DbMigration::ERROR_CODE_MAX_STATEMENT_TIME_EXCEEDED_QUERY_INTERRUPTED)
                                   || str_contains($e->getMessage(), 'maximum statement execution time exceeded')
                                   || str_contains($e->getMessage(), 'max_statement_time exceeded');

        if (false === $isMaxExecutionTimeError) {
            return;
        }

        $message = '';

        if (self::isLookingAtMoreThanOneDay($dateStart, $dateEnd, $minTimestamp)) {
            $message .= ' ' . Piwik::translate('Live_QueryMaxExecutionTimeExceededReasonDateRange');
        }

        if (!empty($segment)) {
            $message .= ' ' . Piwik::translate('Live_QueryMaxExecutionTimeExceededReasonSegment');
        }

        $limitThatCannotBeSelectedInUiButOnlyApi = 550;
        if ($limit > $limitThatCannotBeSelectedInUiButOnlyApi) {
            $message .= ' ' . Piwik::translate('Live_QueryMaxExecutionTimeExceededLimit');
        }

        if (empty($message)) {
            $message .= ' ' . Piwik::translate('Live_QueryMaxExecutionTimeExceededReasonUnknown');
        }

        $message = Piwik::translate('Live_QueryMaxExecutionTimeExceeded') . ' ' . $message;

        $params = array_merge($parameters, [
            'segment' => $segment, 'limit' => $limit,
        ]);

        /**
         * @ignore
         * @internal
         */
        Piwik::postEvent('Live.queryMaxExecutionTimeExceeded', array($params));
        throw new MaxExecutionTimeExceededException($message);
    }

    /**
     * @param Date|null $dateStart
     * @param Date|null $dateEnd
     * @param int|null $minTimestamp
     * @return bool
     * @throws Exception
     */
    public static function isLookingAtMoreThanOneDay($dateStart, $dateEnd, $minTimestamp)
    {
        if (!$dateStart) {
            if (!$minTimestamp) {
                return true;
            } else {
                $dateStart = Date::factory($minTimestamp);
            }
        }

        if (!$dateEnd) {
            $dateEnd = Date::now();
        }

        if ($dateEnd->subHour(36)->isEarlier($dateStart)) {
            return false;
        }

        return true;
    }

    public function splitDatesIntoMultipleQueries($dateStart, $dateEnd, $limit, $offset, $filterSortOrder)
    {
        $virtualDateEnd = $dateEnd;
        if (empty($dateEnd)) {
            $virtualDateEnd = Date::now()->addDay(1);
        }

        $virtualDateStart = $dateStart;
        if (empty($virtualDateStart)) {
            $virtualDateStart = Date::factory(Date::FIRST_WEBSITE_TIMESTAMP);
        }

        $queries = [];
        $hasStartEndDateMoreThanOneDayInBetween = $virtualDateStart && $virtualDateStart->addDay(1)->isEarlier($virtualDateEnd);

        if ($limit && $hasStartEndDateMoreThanOneDayInBetween) {
            if (strtolower($filterSortOrder) !== 'asc') {
                // DESC: From newest to oldest
                $currentEnd = $virtualDateEnd;

                // First query: last day
                $blockStart = $currentEnd->subDay(1);
                $queries[] = [$blockStart, $dateEnd];
                $currentEnd = $blockStart;

                // 7-day block - only if enough space
                if ($virtualDateStart->addDay(7)->isEarlier($currentEnd)) {
                    $blockStart = $currentEnd->subDay(7);
                    $queries[] = [$blockStart, $currentEnd->subSeconds(1)];
                    $currentEnd = $blockStart;
                }

                if (!$offset) {
                    // 30-day block - only if enough space
                    if ($virtualDateStart->addDay(30)->isEarlier($currentEnd)) {
                        $blockStart = $currentEnd->subDay(30);
                        $queries[] = [$blockStart, $currentEnd->subSeconds(1)];
                        $currentEnd = $blockStart;
                    }

                    // 1-year block - only if enough space
                    if ($virtualDateStart->addPeriod(1, 'year')->isEarlier($currentEnd)) {
                        $blockStart = $currentEnd->subYear(1);
                        $queries[] = [$blockStart, $currentEnd->subSeconds(1)];
                        $currentEnd = $blockStart;
                    }
                }

                // Rest
                if ($virtualDateStart->isEarlier($currentEnd)) {
                    $queries[] = [$dateStart, $currentEnd->subSeconds(1)];
                }
            } else {
                // ASC: From oldest to newest
                $currentStart = $virtualDateStart;

                // First query: first day
                $blockEnd = $currentStart->addDay(1);
                $queries[] = [$currentStart, $blockEnd->subSeconds(1)];
                $currentStart = $blockEnd;

                // 7-day block - only if enough space
                if ($currentStart->addDay(7)->isEarlier($virtualDateEnd)) {
                    $blockEnd = $currentStart->addDay(7);
                    $queries[] = [$currentStart, $blockEnd->subSeconds(1)];
                    $currentStart = $blockEnd;
                }

                if (!$offset) {
                    // 30-day block - only if enough space
                    if ($currentStart->addDay(30)->isEarlier($virtualDateEnd)) {
                        $blockEnd = $currentStart->addDay(30);
                        $queries[] = [$currentStart, $blockEnd->subSeconds(1)];
                        $currentStart = $blockEnd;
                    }

                    // 1-year block - only if enough space
                    if ($currentStart->addPeriod(1, 'year')->isEarlier($virtualDateEnd)) {
                        $blockEnd = $currentStart->addPeriod(1, 'year');
                        $queries[] = [$currentStart, $blockEnd->subSeconds(1)];
                        $currentStart = $blockEnd;
                    }
                }

                // Rest
                if ($currentStart->isEarlier($virtualDateEnd)) {
                    $queries[] = [$currentStart, $dateEnd];
                }
            }
        } else {
            $queries[] = array($dateStart, $dateEnd);
        }

        return $queries;
    }

    /**
     * @param $idSite
     * @param $lastMinutes
     * @param $segment
     * @return int
     * @throws Exception
     */
    public function getNumActions($idSite, $lastMinutes, $segment)
    {
        return $this->getLastMinutesCounterForQuery(
            $idSite,
            $lastMinutes,
            $segment,
            'COUNT(*)',
            'log_link_visit_action',
            'log_link_visit_action.server_time >= ?'
        );
    }

    /**
     * @param $idSite
     * @param $lastMinutes
     * @param $segment
     * @return int
     * @throws Exception
     */
    public function getNumVisitsConverted($idSite, $lastMinutes, $segment)
    {
        return $this->getLastMinutesCounterForQuery(
            $idSite,
            $lastMinutes,
            $segment,
            'COUNT(*)',
            'log_conversion',
            'log_conversion.server_time >= ?'
        );
    }

    /**
     * @param $idSite
     * @param $lastMinutes
     * @param $segment
     * @return int
     * @throws Exception
     */
    public function getNumVisits($idSite, $lastMinutes, $segment)
    {
        return $this->getLastMinutesCounterForQuery(
            $idSite,
            $lastMinutes,
            $segment,
            'COUNT(log_visit.visit_last_action_time)',
            'log_visit',
            'log_visit.visit_last_action_time >= ?'
        );
    }

    /**
     * @param $idSite
     * @param $lastMinutes
     * @param $segment
     * @return int
     * @throws Exception
     */
    public function getNumVisitors($idSite, $lastMinutes, $segment)
    {
        return $this->getLastMinutesCounterForQuery(
            $idSite,
            $lastMinutes,
            $segment,
            'COUNT(DISTINCT log_visit.idvisitor)',
            'log_visit',
            'log_visit.visit_last_action_time >= ?'
        );
    }

    private function shouldQuerySleepInTests()
    {
        return $this->queryAndWhereSleepTestsOnly && defined('PIWIK_TEST_MODE') && PIWIK_TEST_MODE;
    }

    private function getLastMinutesCounterForQuery($idSite, $lastMinutes, $segment, $select, $from, $where)
    {
        $lastMinutes = (int)$lastMinutes;

        if (empty($lastMinutes)) {
            return 0;
        }

        [$whereIdSites, $idSites] = $this->getIdSitesWhereClause($idSite, $from);

        $now = null;
        try {
            $now = StaticContainer::get('Tests.now');
        } catch (\Exception $ex) {
            // ignore
        }
        $now = $now ?: time();

        $bind   = $idSites;
        $startDate = Date::factory($now - $lastMinutes * 60);
        $bind[] = $startDate->toString('Y-m-d H:i:s');

        $where = $whereIdSites . "AND " . $where;
        if ($this->shouldQuerySleepInTests()) {
            $where = ' SLEEP(1)';
        }

        $segment = new Segment($segment, $idSite, $startDate, $endDate = null);
        $query   = $segment->getSelectQuery($select, $from, $where, $bind);

        if ($this->shouldQuerySleepInTests()) {
            $query['bind'] = [];
        }

        $query['sql'] = trim($query['sql']);
        if (0 === stripos($query['sql'], 'SELECT')) {
            $query['sql'] = 'SELECT /* Live.getCounters */' . mb_substr($query['sql'], strlen('SELECT'));
        }

        $query['sql'] = DbHelper::addMaxExecutionTimeHintToQuery($query['sql'], $this->getLiveQueryMaxExecutionTime());

        $readerDb = Db::getReader();
        try {
            $numVisitors = $readerDb->fetchOne($query['sql'], $query['bind']);
        } catch (Exception $e) {
            $this->handleMaxExecutionTimeError($readerDb, $e, $segment->getOriginalString(), $startDate, Date::now(), null, 0, $query);
            throw $e;
        }

        return $numVisitors;
    }

    /**
     * @param $idSite
     * @param string $table
     * @return array
     */
    private function getIdSitesWhereClause($idSite, $table = 'log_visit')
    {
        if (is_array($idSite)) {
            $idSites = $idSite;
        } else {
            $idSites = array($idSite);
        }

        Piwik::postEvent('Live.API.getIdSitesString', array(&$idSites));

        $idSitesBind = Common::getSqlStringFieldsArray($idSites);
        $whereClause = $table . ".idsite in ($idSitesBind) ";
        return array($whereClause, $idSites);
    }


    /**
     * Returns the ID of a visitor that is adjacent to another visitor (by time of last action)
     * in the log_visit table.
     *
     * @param int $idSite The ID of the site whose visits should be looked at.
     * @param string $visitorId The ID of the visitor to get an adjacent visitor for.
     * @param string $visitLastActionTime The last action time of the latest visit for $visitorId.
     * @param string $segment
     * @param bool $getNext Whether to retrieve the next visitor or the previous visitor. The next
     *                      visitor will be the visitor that appears chronologically later in the
     *                      log_visit table. The previous visitor will be the visitor that appears
     *                      earlier.
     * @return string|false The hex visitor ID, or false if no adjacent visitor exists.
     */
    public function queryAdjacentVisitorId($idSite, $visitorId, $visitLastActionTime, $segment, $getNext)
    {
        if ($getNext) {
            $visitLastActionTimeCondition = "sub.visit_last_action_time <= ?";
            $orderByDir = "DESC";
        } else {
            $visitLastActionTimeCondition = "sub.visit_last_action_time >= ?";
            $orderByDir = "ASC";
        }

        $visitLastActionDate = Date::factory($visitLastActionTime);
        $dateOneDayAgo = $visitLastActionDate->subDay(1);
        $dateOneDayInFuture = $visitLastActionDate->addDay(1);

        $select = "log_visit.idvisitor, MAX(log_visit.visit_last_action_time) as visit_last_action_time";
        $from = "log_visit";
        $where = "log_visit.idsite = ? AND log_visit.idvisitor <> ? AND visit_last_action_time >= ? and visit_last_action_time <= ?";
        $whereBind = array($idSite, @Common::hex2bin($visitorId), $dateOneDayAgo->toString('Y-m-d H:i:s'), $dateOneDayInFuture->toString('Y-m-d H:i:s'));

        [$consentCondition, $consentBind] = $this->getConsentedVisitsOnlyCondition([$idSite]);
        if ($consentCondition !== '') {
            $where .= ' AND ' . $consentCondition;
            $whereBind = array_merge($whereBind, $consentBind);
        }
        $orderBy = "MAX(log_visit.visit_last_action_time) $orderByDir";
        $groupBy = "log_visit.idvisitor";

        if ($this->shouldQuerySleepInTests()) {
            $where = ' SLEEP(1)';
            $visitLastActionTimeCondition = 'SLEEP(1)';
        }

        $segment = new Segment($segment, [$idSite], $dateOneDayAgo, $dateOneDayInFuture);
        $queryInfo = $segment->getSelectQuery($select, $from, $where, $whereBind, $orderBy, $groupBy);

        $sql = "SELECT /* Live.queryAdjacentVisitorId */ sub.idvisitor, sub.visit_last_action_time FROM ({$queryInfo['sql']}) as sub
                 WHERE $visitLastActionTimeCondition
                 LIMIT 1";
        $bind = array_merge($queryInfo['bind'], array($visitLastActionTime));

        if ($this->shouldQuerySleepInTests()) {
            $bind = [];
        }

        $sql = DbHelper::addMaxExecutionTimeHintToQuery($sql, $this->getLiveQueryMaxExecutionTime());

        $readerDb = Db::getReader();
        try {
            $visitorId = $readerDb->fetchOne($sql, $bind);
        } catch (Exception $e) {
            $this->handleMaxExecutionTimeError($readerDb, $e, $segment->getOriginalString(), Date::now(), Date::now(), null, 1, [
                'sql' => $sql, 'bind' => $bind,
            ]);
            throw $e;
        }

        if (!empty($visitorId)) {
            $visitorId = bin2hex($visitorId);
        }
        return $visitorId;
    }

    /**
     * @param $idSite
     * @param Date $startDate
     * @param Date $endDate
     * @param $segment
     * @param int $offset
     * @param int $limit
     * @param $visitorId
     * @param $minTimestamp
     * @param $filterSortOrder
     * @param string|false $intersectSegment Extra segment intersected at the visit level; see queryLogVisits().
     * @return array
     * @throws Exception
     */
    public function makeLogVisitsQueryString($idSite, $startDate, $endDate, $segment, $offset, $limit, $visitorId, $minTimestamp, $filterSortOrder, $intersectSegment = false)
    {
        [$whereClause, $bindIdSites] = $this->getIdSitesWhereClause($idSite);

        [$whereBind, $where] = $this->getWhereClauseAndBind($whereClause, $bindIdSites, $startDate, $endDate, $visitorId, $minTimestamp);
        [$whereBind, $where] = $this->addIntersectSegmentFilter($idSite, $startDate, $endDate, $intersectSegment, $whereBind, $where);

        if (strtolower($filterSortOrder) !== 'asc') {
            $filterSortOrder = 'DESC';
        }

        $segment = new Segment($segment, $idSite, $startDate, $endDate);

        // Subquery to use the indexes for ORDER BY
        $select = "log_visit.*";
        $from = "log_visit";

        $limit = $limit >= 1 ? (int)$limit : 0;
        $offset = $offset >= 1 ? (int)$offset : 0;

        $orderBy = '';
        if (count($bindIdSites) <= 1) {
            $orderBy = 'log_visit.idsite ' . $filterSortOrder . ', ';
        }

        $orderBy .= "log_visit.visit_last_action_time " . $filterSortOrder;

        $orderBy .= ", log_visit.idvisit " . $filterSortOrder;

        if ($segment->isEmpty()) {
            $groupBy = false;
        } else {
            // see https://github.com/matomo-org/matomo/issues/13861
            $groupBy = 'log_visit.idvisit';
        }

        $innerLimit = $limit;

        $innerQuery = $segment->getSelectQuery($select, $from, $where, $whereBind, $orderBy, $groupBy, $innerLimit, $offset, $forceGroupBy = true);

        $bind = $innerQuery['bind'];

        if (!$visitorId) {
            // for now let's not apply when looking for a specific visitor
            $innerQuery['sql'] = DbHelper::addMaxExecutionTimeHintToQuery(
                $innerQuery['sql'],
                $this->getLiveQueryMaxExecutionTime()
            );
        }

        return array($innerQuery['sql'], $bind);
    }

    /**
     * Augments a WHERE clause so the result is intersected with an independent segment at the visit
     * level. The extra segment is applied as a subquery on log_visit.idvisit (rather than ANDed into
     * the main segment string), so a visit is kept only when it also matches this segment on its own.
     * When no extra segment is given the clause is returned unchanged.
     *
     * @param int|list<int>|string $idSite
     * @param Date|null $startDate
     * @param Date|null $endDate
     * @param string|false $intersectSegment Extra segment to intersect at the visit level; see queryLogVisits().
     * @param array $whereBind Bind values collected so far for the WHERE clause.
     * @param string|false $where The WHERE clause built so far (false when empty).
     * @return array{0: array, 1: string|false} The [bind values, WHERE clause] pair, with the
     *                                           intersection appended when an extra segment was given.
     * @throws Exception
     */
    private function addIntersectSegmentFilter($idSite, $startDate, $endDate, $intersectSegment, array $whereBind, $where): array
    {
        if (empty($intersectSegment)) {
            return [$whereBind, $where];
        }

        // The extra segment must be intersected at the visit level. Appending it to the main segment
        // string would let both same-dimension conditions be satisfied by a single action row; keeping
        // it as a separate subquery on idvisit ensures the visit matches this segment on its own.
        //
        // The outer $where (idsite + date range) is intentionally reused inside the subquery. It is
        // redundant for correctness — idvisit is unique, so the outer WHERE already constrains the
        // result once the IN-intersection is applied — but MySQL does not push the outer predicates
        // into this non-correlated subquery, and the date bound comes only from $where. Reusing it
        // keeps the subquery scanning the same site/date window instead of the whole history.
        $intersectSegment = new Segment($intersectSegment, $idSite, $startDate, $endDate);
        $intersectSegmentQuery = $intersectSegment->getSelectQuery(
            'log_visit.idvisit',
            'log_visit',
            $where,
            $whereBind,
            '',
            'log_visit.idvisit',
            0,
            0,
            true
        );

        $where .= ' AND log_visit.idvisit IN (' . $intersectSegmentQuery['sql'] . ')';
        $whereBind = array_merge($whereBind, $intersectSegmentQuery['bind']);

        return [$whereBind, $where];
    }

    /**
     * @param $idSite
     * @return Site
     */
    protected function makeSite($idSite)
    {
        return new Site($idSite);
    }

    /**
     * for tests only
     * @param $idSite
     * @param $period
     * @param $date
     * @return array{0: Date|null, 1: Date|null}
     * @throws Exception
     * @internal
     */
    public function getStartAndEndDate($idSite, $period, $date): array
    {
        $dateStart = null;
        $dateEnd = null;

        if (!empty($period) && !empty($date)) {
            if ($idSite === 'all' || is_array($idSite)) {
                $currentTimezone = Request::processRequest('SitesManager.getDefaultTimezone');
            } else {
                $currentSite = $this->makeSite($idSite);
                $currentTimezone = $currentSite->getTimezone();
            }

            $dateString = $date;
            if ($period == 'range' || Period::isMultiplePeriod($date, $period)) {
                $processedPeriod = new Range('range', $date);
                if ($parsedDate = Range::parseDateRange($date)) {
                    $dateString = $parsedDate[2];
                }
            } else {
                $processedDate = Date::factory($date);
                if (
                    $date == 'today'
                    || $date == 'now'
                    || $processedDate->toString() == Date::factory('now', $currentTimezone)->toString()
                ) {
                    $processedDate = $processedDate->subDay(1);
                }
                $processedPeriod = Period\Factory::build($period, $processedDate);
            }

            $dateStart = $processedPeriod->getDateStart()->setTimezone($currentTimezone);

            $now = Date::now();
            if ($dateStart->isLater($now)) {
                $dateStart = $now;
            }

            if (
                !in_array($date, array('now', 'today', 'yesterdaySameTime'))
                && !str_contains($date, 'last')
                && !str_contains($date, 'previous')
                && Date::factory($dateString)->toString('Y-m-d') != Date::factory('now', $currentTimezone)->toString()
            ) {
                $dateEnd = $processedPeriod->getDateEnd()->setTimezone($currentTimezone);
                $dateEnd = $dateEnd->addDay(1);

                if ($dateEnd->isLater(Date::now())) {
                    // making sure dateEnd is bit higher than start date plus in case a second past by now ...
                    $dateEnd = $now->addPeriod(1, 'second');
                }
            }
        }

        return [$dateStart, $dateEnd];
    }

    /**
     * @param string $whereClause
     * @param array $bindIdSites
     * @param Date|null $startDate
     * @param Date|null $endDate
     * @param $visitorId
     * @param $minTimestamp
     * @return array
     * @throws Exception
     */
    private function getWhereClauseAndBind($whereClause, $bindIdSites, $startDate, $endDate, $visitorId, $minTimestamp)
    {
        $where = [];
        if (!empty($whereClause)) {
            $where[] = $whereClause;
        }
        $whereBind = $bindIdSites;

        [$consentCondition, $consentBind] = $this->getConsentedVisitsOnlyCondition($bindIdSites);
        if ($consentCondition !== '') {
            $where[] = $consentCondition;
            $whereBind = array_merge($whereBind, $consentBind);
        }

        if (!empty($visitorId)) {
            $where[] = "log_visit.idvisitor = ? ";
            $whereBind[] = @Common::hex2bin($visitorId);
        }

        if (!empty($minTimestamp)) {
            $where[] = "log_visit.visit_last_action_time > ? ";
            $whereBind[] = date("Y-m-d H:i:s", $minTimestamp);
        }

        // SQL Filter with provided period
        if (!empty($startDate)) {
            $where[] = "log_visit.visit_last_action_time >= ?";
            $whereBind[] = $startDate->toString('Y-m-d H:i:s');
        }

        if (!empty($endDate)) {
            $where[] = " log_visit.visit_last_action_time <= ?";
            $whereBind[] = $endDate->toString('Y-m-d H:i:s');
        }

        if (count($where) > 0) {
            $where = join("
				AND ", $where);
        } else {
            $where = false;
        }
        return array($whereBind, $where);
    }

    /**
     * Returns the visits with the given ids, most recent first, that belong to the websites the visits log would
     * query for the given website (the `Live.API.getIdSitesString` event can replace it), keeping only the websites
     * whose visits log is available. On a website whose visits log may only list the visits of visitors who gave
     * consent, only those are returned, even on a copy made by {@link withoutConsentFilter()}, except while the
     * policy enforcement is bypassed.
     *
     * Neither checks access nor bounds or validates the visit ids: callers must go through
     * {@link API::getVisitsDetailsByIdVisits()}.
     *
     * @param int[] $idVisits
     * @return array<int, array<string, mixed>> The log_visit rows, as {@link queryLogVisits()} returns them
     * @internal
     */
    public function queryLogVisitsByIdVisits(int $idSite, array $idVisits): array
    {
        if (empty($idVisits)) {
            return [];
        }

        [, $idSites] = $this->getIdSitesWhereClause($idSite);

        $idSites = array_values(array_filter(array_map('intval', $idSites), function (int $id): bool {
            return $id > 0 && Live::isVisitorLogAvailable($id);
        }));

        if (empty($idSites)) {
            return [];
        }

        $idVisits = array_map('intval', $idVisits);
        $where = [
            'log_visit.idsite IN (' . Common::getSqlStringFieldsArray($idSites) . ')',
            'log_visit.idvisit IN (' . Common::getSqlStringFieldsArray($idVisits) . ')',
        ];
        $bind = array_merge($idSites, $idVisits);

        $model = clone $this;
        $model->limitToConsentedVisits = true;
        [$consentCondition, $consentBind] = $model->getConsentedVisitsOnlyCondition($idSites);
        if ($consentCondition !== '') {
            $where[] = $consentCondition;
            $bind = array_merge($bind, $consentBind);
        }

        $sql = 'SELECT /* Live.queryLogVisitsByIdVisits */ log_visit.* FROM ' . Common::prefixTable('log_visit') . ' AS log_visit
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY log_visit.visit_last_action_time DESC, log_visit.idvisit DESC';

        $sql = DbHelper::addMaxExecutionTimeHintToQuery($sql, $this->getLiveQueryMaxExecutionTime());

        $readerDb = Db::getReader();
        try {
            return $readerDb->fetchAll($sql, $bind);
        } catch (Exception $e) {
            $this->handleMaxExecutionTimeError($readerDb, $e, '', Date::now(), Date::now(), null, 0, [
                'sql' => $sql, 'bind' => $bind,
            ]);
            throw $e;
        }
    }

    /**
     * Returns a copy of this model whose queries also return the visits of visitors who did not give consent on
     * websites whose visits log may only list consented visits.
     *
     * Only for callers that never show the visits they get, such as checking whether a segment matches any visit.
     */
    public function withoutConsentFilter(): self
    {
        $model = clone $this;
        $model->limitToConsentedVisits = false;

        return $model;
    }

    /**
     * Returns the condition that keeps, on the given websites whose visits log may only list the visits of visitors
     * who gave consent (see {@link Live::isVisitorLogLimitedToConsentedVisits()}), only those visits, so no caller
     * can list another visit of such a website, whatever the segment it passes.
     *
     * @param array<int|string> $idSites
     * @return array{0: string, 1: array<int|string>} The SQL condition, empty if no website is limited, and its bind
     */
    public function getConsentedVisitsOnlyCondition(array $idSites): array
    {
        if (!$this->limitToConsentedVisits) {
            return ['', []];
        }

        $limitedIdSites = array_values(array_filter($idSites, function ($idSite) {
            return Live::isVisitorLogLimitedToConsentedVisits((int) $idSite);
        }));

        if (empty($limitedIdSites)) {
            return ['', []];
        }

        if (count($limitedIdSites) === count($idSites)) {
            return ['log_visit.consent = ?', [Consent::CONSENTED]];
        }

        $limitedIdSitesBind = Common::getSqlStringFieldsArray($limitedIdSites);

        return [
            "(log_visit.idsite NOT IN ($limitedIdSitesBind) OR log_visit.consent = ?)",
            array_merge($limitedIdSites, [Consent::CONSENTED]),
        ];
    }

    private function getLiveQueryMaxExecutionTime()
    {
        return Config::getInstance()->General['live_query_max_execution_time'];
    }
}
