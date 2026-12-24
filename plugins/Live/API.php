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
use Piwik\Config\GeneralConfig;
use Piwik\DataTable;
use Piwik\Date;
use Piwik\Piwik;
use Piwik\Plugins\PrivacyManager\DataRounding;
use Piwik\Site;
use Piwik\Log\LoggerInterface;

/**
 * @see plugins/Live/Visitor.php
 */
require_once PIWIK_INCLUDE_PATH . '/plugins/Live/Visitor.php';
require_once PIWIK_INCLUDE_PATH . '/plugins/UserCountry/functions.php';

/**
 * The Live! API lets you access complete visit level information about your visitors. Combined with the power of <a href='https://matomo.org/docs/analytics-api/segmentation/' target='_blank'>Segmentation</a>,
 * you will be able to request visits filtered by any criteria.
 *
 * The method "getLastVisitsDetails" will return extensive <a href='https://matomo.org/guide/apis/raw-data/'>RAW data</a> for each visit, which includes: server time, visitId, visitorId,
 * visitorType (new or returning), number of pages, list of all pages (and events, file downloaded and outlinks clicked),
 * custom variables names and values set to this visit, number of goal conversions (and list of all Goal conversions for this visit,
 * with time of conversion, revenue, URL, etc.), but also other attributes such as: days since last visit, days since first visit,
 * country, continent, visitor IP,
 * provider, referrer used (referrer name, keyword if it was a search engine, full URL), campaign name and keyword, operating system,
 * browser, type of screen, resolution, supported browser plugins (flash, java, silverlight, pdf, etc.), various dates & times format to make
 * it easier for API users... and more!
 *
 * With the parameter <a href='https://matomo.org/docs/analytics-api/segmentation/' rel='noreferrer' target='_blank'>'&segment='</a> you can filter the
 * returned visits by any criteria (visitor IP, visitor ID, country, keyword used, time of day, etc.).
 *
 * The method "getCounters" is used to return a simple counter: visits, number of actions, number of converted visits, in the last N minutes.
 *
 * See also the documentation about <a href='https://matomo.org/docs/real-time/' rel='noreferrer' target='_blank'>Real time widget and visitor level reports</a> in Matomo.
 * You may also be interested in steps to <a href='https://matomo.org/faq/how-to/faq_24536/'>export your RAW data to a data warehouse</a>.
 * @method static \Piwik\Plugins\Live\API getInstance()
 */
class API extends \Piwik\Plugin\API
{
    private const MAX_ID_VISITS_PER_LOOKUP = 500;

    private LoggerInterface $logger;

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    /**
     * Returns simple live counters for visits over the last N minutes.
     *
     * @param int|int[] $idSite Website ID or IDs to query.
     * @param int $lastMinutes Number of minutes to look back at, between 1 and 2880.
     * @param string|null|false $segment Custom segment to filter the counters.
     *                                   Example: "referrerName==example.com"
     *                                   Supports AND (;) and OR (,) operators.
     * @param string|string[] $showColumns Optional columns to include, for example `visits` or `actions`.
     * @param string|string[] $hideColumns Optional columns to omit from the response.
     * @return array<int, array<string, int>> A single-row array containing the requested counters.
     */
    public function getCounters($idSite, int $lastMinutes, $segment = false, $showColumns = [], $hideColumns = []): array
    {
        Piwik::checkUserHasViewAccess($idSite);

        if ($lastMinutes < 1 || $lastMinutes > 2880) {
            throw new \InvalidArgumentException('lastMinutes only accepts values between 1 and 2880');
        }

        $model = new Model();

        if (is_string($showColumns)) {
            $showColumns = explode(',', $showColumns);
        }

        if (is_string($hideColumns)) {
            $hideColumns = explode(',', $hideColumns);
        }

        $counters = array();

        $hasVisits = true;
        if ($this->shouldColumnBePresentInResponse('visits', $showColumns, $hideColumns)) {
            $counters['visits'] = $model->getNumVisits($idSite, $lastMinutes, $segment);
            $hasVisits = !empty($counters['visits']);
        }

        if ($this->shouldColumnBePresentInResponse('actions', $showColumns, $hideColumns)) {
            if ($hasVisits) {
                $counters['actions'] = $model->getNumActions($idSite, $lastMinutes, $segment);
            } else {
                $counters['actions'] = 0;
            }
        }

        if ($this->shouldColumnBePresentInResponse('visitors', $showColumns, $hideColumns)) {
            if ($hasVisits) {
                $counters['visitors'] = $model->getNumVisitors($idSite, $lastMinutes, $segment);
            } else {
                $counters['visitors'] = 0;
            }
        }

        if ($this->shouldColumnBePresentInResponse('visitsConverted', $showColumns, $hideColumns)) {
            if ($hasVisits) {
                $counters['visitsConverted'] = $model->getNumVisitsConverted($idSite, $lastMinutes, $segment);
            } else {
                $counters['visitsConverted'] = 0;
            }
        }

        // Apply privacy-safe rounding to the counters when data rounding is enforced (e.g. CNIL mode),
        // so the aggregated real-time reports do not expose near-single-user volumes.
        if ($this->shouldRoundCounters($idSite)) {
            foreach ($counters as $name => $value) {
                $counters[$name] = DataRounding::roundCount($value);
            }
        }

        return array($counters);
    }

    /**
     * @param int|int[]|string $idSite
     */
    private function shouldRoundCounters($idSite): bool
    {
        try {
            $idSites = Site::getIdSitesFromIdSitesString($idSite, false, false);
        } catch (\Throwable $e) {
            return false;
        }

        return DataRounding::isDataRoundingEnabledForAnySites($idSites);
    }

    /**
     * @param list<string> $showColumns
     * @param list<string> $hideColumns
     */
    private function shouldColumnBePresentInResponse(string $column, array $showColumns, array $hideColumns): bool
    {
        $show = (empty($showColumns) || in_array($column, $showColumns));
        $hide = in_array($column, $hideColumns);

        return $show && !$hide;
    }

    /**
     * Returns whether the visitor profile is enabled for the given site selection.
     *
     * @param int|string|int[] $idSite Website ID or site selection to query.
     * @return bool Whether visitor profiles are enabled.
     */
    public function isVisitorProfileEnabled($idSite): bool
    {
        Piwik::checkUserHasViewAccess($idSite);

        return Live::isVisitorProfileEnabled($idSite);
    }

    /**
     * Returns the most recent visit details for one or more websites.
     * Websites with the visits log disabled are excluded from the query, and a request that
     * targets only disabled websites is rejected. A website whose visits log only lists the visits
     * of visitors who gave consent returns only those visits.
     *
     * @param int|string|int[] $idSite Website ID(s) to query.
     *                                 - Single site ID (e.g. 1)
     *                                 - Multiple site IDs (e.g. [1, 4, 5])
     *                                 - Comma-separated list ("1,4,5") or "all"
     * @param 'day'|'week'|'month'|'year'|'range'|false $period Optional period restriction.
     * @param string|false $date Optional date or date range restriction.
     * @param string|null|false $segment Custom segment to filter the visits.
     *                                   Example: "referrerName==example.com"
     *                                   Supports AND (;) and OR (,) operators.
     * @param int|false $countVisitorsToFetch Deprecated explicit row limit. Prefer `filter_offset` and `filter_limit`.
     * @param int|false $minTimestamp Optional minimum timestamp for incremental refreshes or pagination.
     * @param bool $flat Whether to flatten action details into the visit rows.
     * @param bool $doNotFetchActions Whether to skip fetching action details for better performance.
     * @param bool $enhanced Whether plugins should enrich the returned visit details.
     * @param string|false $intersectSegment Optional extra segment intersected with the result at the
     *                                        visit level rather than combined with $segment. Unlike
     *                                        $segment (whose conditions are ANDed and may all match on a
     *                                        single action row), a visit is kept only when it also
     *                                        matches this segment on its own. Used by the segmented
     *                                        visitor log row action so a clicked row further restricts
     *                                        the visits without collapsing same-dimension conditions.
     *                                        See Model::queryLogVisits().
     * @return DataTable Recent visit details.
     */
    public function getLastVisitsDetails($idSite, $period = false, $date = false, $segment = false, $countVisitorsToFetch = false, $minTimestamp = false, $flat = false, $doNotFetchActions = false, $enhanced = false, $intersectSegment = false): DataTable
    {
        Piwik::checkUserHasViewAccess($idSite);
        $idSites = Site::getIdSitesFromIdSitesString($idSite, false, true);
        if (is_array($idSites) && count($idSites) === 1) {
            $idSites = array_shift($idSites);
        }
        Piwik::checkUserHasViewAccess($idSites);

        if (is_numeric($minTimestamp)) {
            $minTimestamp = (int) $minTimestamp;
        } else {
            $minTimestamp = false;
        }

        if (Request::isCurrentApiRequestTheRootApiRequest() || !in_array(Request::getRootApiRequestMethod(), ['API.getSuggestedValuesForSegment', 'PrivacyManager.findDataSubjects'])) {
            if (is_array($idSites)) {
                // Drop disabled sites from the query scope entirely, not just for the emptiness
                // check below; otherwise a mixed request would still return a disabled site's data.
                // A site whose visits log only lists consented visits is kept: the model limits it to them.
                $idSites = array_values(array_filter($idSites, function ($idSite) {
                    return Live::isVisitorLogAvailable($idSite);
                }));
                if (empty($idSites)) {
                    throw new Exception('Visits log is deactivated for all given websites (idSite=' . json_encode($idSite) . ').');
                }
            } else {
                Live::checkIsVisitorLogAvailable($idSites);
            }
        }

        if ($countVisitorsToFetch !== false) {
            $filterLimit     = (int) $countVisitorsToFetch;
            $filterOffset    = 0;
        } else {
            $filterLimit  = \Piwik\Request::fromRequest()->getIntegerParameter('filter_limit', 10);
            $filterOffset = \Piwik\Request::fromRequest()->getIntegerParameter('filter_offset', 0);
        }

        $filterSortOrder = \Piwik\Request::fromRequest()->getStringParameter('filter_sort_order', '');
        // Normalize an empty value (e.g. an empty request parameter) to the documented false default.
        if ($intersectSegment === '') {
            $intersectSegment = false;
        }

        $dataTable = $this->loadLastVisitsDetailsFromDatabase($idSites, $period, $date, $segment, $filterOffset, $filterLimit, $minTimestamp, $filterSortOrder, $visitorId = false, $intersectSegment);
        $this->addFilterToCleanVisitors($dataTable, $flat, $doNotFetchActions);

        $filterSortColumn = \Piwik\Request::fromRequest()->getStringParameter('filter_sort_column', '');

        if ($filterSortColumn) {
            $this->logger->warning('Sorting the API method "Live.getLastVisitDetails" by column is currently not supported. To avoid this warning remove the URL parameter "filter_sort_column" from your API request.');
        }

        // Usually one would Sort a DataTable and then apply a Limit. In this case we apply a Limit first in SQL
        // for fast offset usage see https://github.com/piwik/piwik/issues/7458. Sorting afterwards would lead to a
        // wrong sorting result as it would only sort the limited results. Therefore we do not support a Sort for this
        // API
        $dataTable->disableFilter('Sort');
        $dataTable->disableFilter('Limit'); // limit is already applied here

        return $dataTable;
    }

    /**
     * Returns a visitor profile built from the visitor's recent visits.
     *
     * @param int $idSite The numeric ID of the website to query.
     * @param string|false $visitorId Optional visitor ID. If omitted, the most recent visitor is used.
     * @param string|null|false $segment Custom segment to filter the profile lookup.
     *                                   Example: "referrerName==example.com"
     *                                   Supports AND (;) and OR (,) operators.
     * @param int|false $limitVisits Optional maximum number of visits to include in the profile.
     * @return array<string, mixed> Visitor profile data, or an empty array if no visitor is found.
     */
    public function getVisitorProfile(int $idSite, $visitorId = false, $segment = false, $limitVisits = false): array
    {
        Piwik::checkUserHasViewAccess($idSite);
        Live::checkIsVisitorProfileAvailable($idSite);

        if (!is_numeric($limitVisits) || $limitVisits <= 0) {
            $limitVisits = VisitorProfile::VISITOR_PROFILE_MAX_VISITS_TO_SHOW;
        } else {
            $limitVisits = (int) $limitVisits;
        }

        if ($visitorId === false) {
            $visitorId = $this->getMostRecentVisitorId($idSite, $segment);
        }

        $limit = GeneralConfig::getConfigValue('live_visitor_profile_max_visits_to_aggregate');

        $visits = $this->loadLastVisitsDetailsFromDatabase(
            $idSite,
            $period = false,
            $date = false,
            $segment,
            $offset = 0,
            $limit,
            false,
            false,
            $visitorId
        );
        $this->addFilterToCleanVisitors($visits, $flat = false, $doNotFetchActions = false, $filterNow = true);

        if ($visits->getRowsCount() == 0) {
            return array();
        }

        $profile = new VisitorProfile($idSite);
        $result = $profile->makeVisitorProfile($visits, $visitorId, $segment, $limitVisits);

        return $result;
    }

    /**
     * Returns the visitor ID of the most recent visit.
     * The visits log must be enabled for the website; the request is rejected otherwise.
     *
     * @param int $idSite The numeric ID of the website to query.
     * @param string|null|false $segment Custom segment to filter the lookup.
     *                                   Example: "referrerName==example.com"
     *                                   Supports AND (;) and OR (,) operators.
     * @return string|false Visitor ID of the most recent matching visit, or `false` if none is found.
     */
    public function getMostRecentVisitorId(int $idSite, $segment = false)
    {
        Piwik::checkUserHasViewAccess($idSite);
        Live::checkIsVisitorLogAvailable($idSite);

        // for faster performance search for a visitor within the last 7 days first
        $minTimestamp = Date::now()->subDay(7)->getTimestamp();

        $dataTable = $this->loadLastVisitsDetailsFromDatabase(
            $idSite,
            $period = false,
            $date = false,
            $segment,
            $offset = 0,
            $limit = 1,
            $minTimestamp
        );

        if (0 >= $dataTable->getRowsCount()) {
            $minTimestamp = Date::now()->subYear(1)->getTimestamp();
            // no visitor found in last 7 days, look further back for up to 1 year. This query will be slower
            $dataTable = $this->loadLastVisitsDetailsFromDatabase(
                $idSite,
                $period = false,
                $date = false,
                $segment,
                $offset = 0,
                $limit = 1,
                $minTimestamp
            );
        }

        if (0 >= $dataTable->getRowsCount()) {
            // no visitor found in last year, look over all logs. This query might be quite slow
            $dataTable = $this->loadLastVisitsDetailsFromDatabase(
                $idSite,
                $period = false,
                $date = false,
                $segment,
                $offset = 0,
                $limit = 1
            );
        }

        if (0 >= $dataTable->getRowsCount()) {
            return false;
        }

        $visitorFactory = new VisitorFactory();
        $visitDetails   = $dataTable->getFirstRow()->getColumns();
        $visitor        = $visitorFactory->create($visitDetails);

        return $visitor->getVisitorId();
    }

    /**
     * Returns the very first visit for the given visitor ID.
     *
     * @param int|int[] $idSite
     * @param string|false $visitorId
     * @return DataTable The first matching visit, or an empty table if no visitor ID is provided.
     * @internal
     *
     */
    public function getFirstVisitForVisitorId($idSite, $visitorId): DataTable
    {
        Piwik::checkUserHasViewAccess($idSite);
        Live::checkIsVisitorProfileAvailable($idSite);

        if (empty($visitorId)) {
            return new DataTable();
        }

        $model = new Model();
        $data = $model->queryLogVisits($idSite, false, false, false, 0, 1, $visitorId, false, 'ASC');
        $dataTable = $this->makeVisitorTableFromArray($data);
        $this->addFilterToCleanVisitors($dataTable, false, true);

        return $dataTable;
    }

    /**
     * Returns the visits with the given ids, with the same details as `getLastVisitsDetails` (including the action
     * details unless `$doNotFetchActions` is set, and what plugins add to each visit), most recent first.
     *
     * Requires view access to the website and its visits log to be available, as `getLastVisitsDetails` does for
     * one website. The visits are looked up in the websites the visits log would query for this website (a
     * `Live.API.getIdSitesString` listener can replace it), keeping only those whose visits log is available. On a
     * website whose visits log may only list the visits of visitors who gave consent
     * (see {@link Live::isVisitorLogLimitedToConsentedVisits()}), only those visits are returned, except while the
     * policy enforcement is bypassed (see {@link \Piwik\Policy\PolicyEnforcementBypass::run()}), as in the rest of
     * the visits log. A visit that does not exist, is outside these websites or may not be listed is left out of the
     * result in the same way.
     *
     * Not available over HTTP.
     *
     * @param array<int|string> $idVisits At most 500 visit ids, each a positive int or a string of digits without
     *                                    leading zero; duplicates are ignored
     * @param bool $doNotFetchActions Whether to skip the action details, as in `getLastVisitsDetails`
     * @ignore
     * @internal
     */
    public function getVisitsDetailsByIdVisits(int $idSite, array $idVisits, bool $doNotFetchActions = false): DataTable
    {
        if ($idSite < 1) {
            // the visits log checks would otherwise fall back to the idSite of the current request
            throw new \InvalidArgumentException('The website id must be a positive integer.');
        }

        Piwik::checkUserHasViewAccess($idSite);
        Live::checkIsVisitorLogAvailable($idSite);

        $idVisits = array_values(array_unique(array_map(function ($idVisit): int {
            if (is_int($idVisit) && $idVisit > 0) {
                return $idVisit;
            }

            // filter_var() rejects a leading zero and a value beyond PHP_INT_MAX, ctype_digit() signs and spaces
            $validated = is_string($idVisit) && ctype_digit($idVisit)
                ? filter_var($idVisit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            if (false === $validated) {
                throw new \InvalidArgumentException('Each visit id must be a positive integer.');
            }

            return $validated;
        }, $idVisits)));

        if (count($idVisits) > self::MAX_ID_VISITS_PER_LOOKUP) {
            throw new \InvalidArgumentException('At most ' . self::MAX_ID_VISITS_PER_LOOKUP . ' visits can be looked up at once.');
        }

        $model = new Model();
        $rows = $model->queryLogVisitsByIdVisits($idSite, $idVisits);
        if (empty($rows)) {
            return new DataTable();
        }

        $dataTable = $this->makeVisitorTableFromArray($rows);
        $this->addFilterToCleanVisitors($dataTable, $flat = false, $doNotFetchActions, $filterNow = true);

        return $dataTable;
    }

    /**
     * Returns the most recent UTC datetime when an action was performed for the given website or websites.
     *
     * @param int|int[] $idSite Website ID or IDs to query.
     * @param 'day'|'week'|'month'|'year'|'range'|null $period Optional period restriction.
     * @param string|null $date Optional date or date range restriction.
     * @return string Most recent visit datetime in UTC, or an empty string if none exists.
     */
    public function getMostRecentVisitsDateTime($idSite, ?string $period = null, ?string $date = null): string
    {
        Piwik::checkUserHasViewAccess($idSite);

        $model = new Model();
        return $model->getMostRecentVisitsDateTime($idSite, $period, $date);
    }

    /**
     * @param bool $flat
     * @param bool $doNotFetchActions
     * @param bool $filterNow
     */
    private function addFilterToCleanVisitors(
        DataTable $dataTable,
        $flat = false,
        $doNotFetchActions = false,
        $filterNow = false
    ): void {
        $filter = 'queueFilter';
        if ($filterNow) {
            $filter = 'filter';
        }

        $dataTable->$filter(function ($table) use ($flat, $doNotFetchActions) {
            /** @var DataTable $table */
            $visitorFactory = new VisitorFactory();

            // live api is not summable, prevents errors like "Unexpected ECommerce status value"
            $table->deleteRow(DataTable::ID_SUMMARY_ROW);

            $actionsByVisitId = array();

            if (!$doNotFetchActions) {
                $visitIds = $table->getColumn('idvisit');

                $visitorDetailsManipulators = Visitor::getAllVisitorDetailsInstances();

                foreach ($visitorDetailsManipulators as $instance) {
                    $instance->provideActionsForVisitIds($actionsByVisitId, $visitIds);
                }
            }

            foreach ($table->getRows() as $visitorDetailRow) {
                $visitorDetailsArray = Visitor::cleanVisitorDetails($visitorDetailRow->getColumns());

                $visitor = $visitorFactory->create($visitorDetailsArray);
                $visitorDetailsArray = $visitor->getAllVisitorDetails();

                $visitorDetailsArray['actionDetails'] = array();
                if (!$doNotFetchActions) {
                    $bulkFetchedActions = [];

                    if (isset($actionsByVisitId[$visitorDetailsArray['idVisit']])) {
                        $bulkFetchedActions = $actionsByVisitId[$visitorDetailsArray['idVisit']];
                        unset($actionsByVisitId[$visitorDetailsArray['idVisit']]);
                    }

                    $visitorDetailsArray = Visitor::enrichVisitorArrayWithActions($visitorDetailsArray, $bulkFetchedActions);
                }

                if ($flat) {
                    $visitorDetailsArray = Visitor::flattenVisitorDetailsArray($visitorDetailsArray);
                }

                $visitorDetailRow->setColumns($visitorDetailsArray);
            }
        });
    }

    /**
     * @param int|int[] $idSite
     * @param string|false $period
     * @param string|false $date
     * @param string|null|false $segment
     * @param int $offset
     * @param int $limit
     * @param int|false $minTimestamp
     * @param string|false $filterSortOrder
     * @param string|false $visitorId
     * @param string|false $intersectSegment Extra segment intersected at the visit level; see Model::queryLogVisits().
     */
    private function loadLastVisitsDetailsFromDatabase($idSite, $period, $date, $segment = false, $offset = 0, $limit = 100, $minTimestamp = false, $filterSortOrder = false, $visitorId = false, $intersectSegment = false): DataTable
    {
        $model = new Model();
        [$data, $hasMoreVisits] = $model->queryLogVisits($idSite, $period, $date, $segment, $offset, $limit, $visitorId, $minTimestamp, $filterSortOrder, true, $intersectSegment);
        return $this->makeVisitorTableFromArray($data, $hasMoreVisits);
    }

    /**
     * @param array $data
     */
    private function makeVisitorTableFromArray(array $data, ?bool $hasMoreVisits = null): DataTable
    {
        $dataTable = new DataTable();

        $dataTable->addRowsFromSimpleArray($data);

        if (!empty($data[0])) {
            $columnsToNotAggregate = array_map(function () {
                return 'skip';
            }, $data[0]);

            $dataTable->setMetadata(DataTable::COLUMN_AGGREGATION_OPS_METADATA_NAME, $columnsToNotAggregate);
        }

        if (null !== $hasMoreVisits) {
            $dataTable->setMetadata('hasMoreVisits', $hasMoreVisits);
        }

        return $dataTable;
    }
}
