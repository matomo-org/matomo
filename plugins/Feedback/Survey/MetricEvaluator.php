<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\Survey;

use Piwik\Archive;
use Piwik\Archive\ArchiveState;
use Piwik\Common;
use Piwik\DataTable;
use Piwik\Date;
use Piwik\Db;
use Piwik\Log\LoggerInterface;
use Piwik\Period\Range;

/**
 * Evaluates the stored campaigns' metric rules against the archives already stored, and keeps
 * whether each campaign matched in {@link MetricResults} for {@link CampaignSelector}.
 *
 * Runs once after each successful refresh of the campaign list, from the scheduled tasks or the
 * refresh command, never from a page load. It never starts archiving: a rule whose data has not
 * been archived does not match.
 *
 * A total is the sum over every website and every period the rule's date covers. It counts only
 * when every archive found for it is complete, ie neither invalidated nor written before its
 * period ended, and when each period has at least one. A website without an archive for a period
 * adds nothing, as Matomo stores no archive for a website without visits. Missing data can so only
 * lower a total, and a rule only has a minimum, so it can never make a rule match.
 *
 * @internal
 */
class MetricEvaluator
{
    /**
     * Websites read in one archive query, to bound the query and the memory one read takes.
     */
    protected const SITES_PER_QUERY = 500;

    /**
     * Tables (websites × periods) one archive query loads at most, so a rule covering many
     * periods reads fewer websites at a time.
     */
    private const TABLES_PER_QUERY = 5000;

    /**
     * More rules than this in one campaign cannot be evaluated, so a single campaign cannot make
     * the evaluation read an unbounded number of totals.
     */
    private const MAX_RULES_PER_CAMPAIGN = 10;

    private CampaignStore $store;
    private MetricResults $results;
    private Cohort $cohort;
    private LoggerInterface $logger;

    /**
     * @var array<string, float|null> by {@link MetricRule::getTotalKey()}, for one evaluation
     */
    private array $totals = [];

    /**
     * @var int[]|null loaded by the first rule read in an evaluation
     */
    private ?array $idSites = null;

    public function __construct(CampaignStore $store, MetricResults $results, Cohort $cohort, LoggerInterface $logger)
    {
        $this->store = $store;
        $this->results = $results;
        $this->cohort = $cohort;
        $this->logger = $logger;
    }

    /**
     * Never throws: it runs from the refresh, which must not fail because of it. When it cannot
     * finish, no result is stored for the current list, so no campaign with metric rules matches.
     */
    public function evaluate(): void
    {
        $this->totals = [];
        $this->idSites = null;

        try {
            $refreshedAt = $this->store->getRefreshedAt();
            if (null === $refreshedAt) {
                return;
            }

            // two refreshes within one second share a refreshedAt: results of the earlier list must not
            // outlive a failed evaluation of the later one
            $this->results->save([], $refreshedAt);

            $results = [];
            foreach ($this->store->getCampaigns() as $campaign) {
                $rules = $campaign['metrics'] ?? null;
                if (null === $rules || [] === $rules) {
                    continue;
                }

                // a campaign outside this installation's cohort is never selected, so its rules need no reading
                $results[(string) $campaign['id']] = $this->cohort->includes($campaign) && $this->matchesAll($rules);
            }

            $this->results->save($results, $refreshedAt);
        } catch (\Throwable $e) {
            $this->logger->warning('Could not evaluate the survey campaign metrics: {message}', [
                'message' => $e->getMessage(),
                'ignoreInScreenWriter' => true,
            ]);
        } finally {
            $this->totals = [];
        }
    }

    /**
     * @param mixed $rules a campaign's `metrics`, as the Marketplace sent them
     */
    private function matchesAll($rules): bool
    {
        if (!is_array($rules) || !array_is_list($rules) || count($rules) > self::MAX_RULES_PER_CAMPAIGN) {
            return false;
        }

        foreach ($rules as $data) {
            $rule = MetricRule::fromArray($data);
            if (null === $rule) {
                return false;
            }

            $key = $rule->getTotalKey();
            if (!array_key_exists($key, $this->totals)) {
                $this->totals[$key] = $this->readTotal($rule);
            }

            if (null === $this->totals[$key] || $this->totals[$key] < $rule->getMin()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return float|null null when the archives cannot give a total
     */
    protected function readTotal(MetricRule $rule): ?float
    {
        $idSites = $this->idSites ??= $this->getAllSiteIds();
        if ([] === $idSites) {
            return null;
        }

        $total = 0.0;
        $periodsWithArchive = [];
        $periods = [];

        $lastTableId = DataTable\Manager::getInstance()->getMostRecentTableId();

        try {
            [$dates, $periodCount] = $this->resolveDates($rule);
            $sitesPerQuery = max(1, min(static::SITES_PER_QUERY, intdiv(self::TABLES_PER_QUERY, $periodCount)));

            foreach (array_chunk($idSites, $sitesPerQuery) as $chunk) {
                $archive = Archive::build($chunk, $rule->getPeriod(), $dates);
                if (!$archive instanceof Archive) {
                    // a query from a replaced archive query factory cannot be kept from archiving
                    return null;
                }
                $archive->forceFetchingWithoutLaunchingArchiving();

                foreach ($this->getTablesWithPeriod($archive->getDataTableFromNumeric([$rule->getRecordName()])) as [$period, $table]) {
                    $periods[$period] = true;

                    $state = $table->getMetadata(DataTable::ARCHIVE_STATE_METADATA_NAME);
                    if (empty($state)) {
                        // no archive for this website and period
                        continue;
                    }

                    if (ArchiveState::COMPLETE !== $state) {
                        return null;
                    }

                    $row = $table->getFirstRow();
                    $value = $row ? $row->getColumn($rule->getRecordName()) : false;
                    $total += is_numeric($value) ? (float) $value : 0.0;
                    $periodsWithArchive[$period] = true;
                }

                DataTable\Manager::getInstance()->deleteAll($lastTableId);
            }
        } catch (\Exception $e) {
            // eg a date Matomo does not accept, or a record of a deactivated plugin
            $this->logger->debug('Could not read a survey campaign metric: {message}', ['message' => $e->getMessage()]);

            return null;
        } finally {
            DataTable\Manager::getInstance()->deleteAll($lastTableId);
        }

        if ([] === $periods || count($periodsWithArchive) !== count($periods)) {
            return null;
        }

        return $total;
    }

    /**
     * Matomo resolves relative dates in the timezone of the websites queried, UTC for several,
     * while an archive is complete only once its period has ended in its own website's timezone.
     * So relative dates are resolved once, against the current date at UTC-12, by when every
     * period they cover has ended for every website.
     *
     * @return array{0: string, 1: int} `YYYY-MM-DD` or `YYYY-MM-DD,YYYY-MM-DD`, and how many periods that covers
     */
    private function resolveDates(MetricRule $rule): array
    {
        $date = $rule->getDate();
        $today = Date::factory(Date::factory('now', 'UTC-12')->toString());

        if ('yesterday' === $date) {
            $date = $today->subDay(1)->toString();
        } elseif (str_starts_with($date, 'previous')) {
            $range = new Range($rule->getPeriod(), $date, 'UTC', $today);
            $date = $range->getDateStart()->toString() . ',' . $range->getDateEnd()->toString();
        }

        if (!str_contains($date, ',')) {
            return [$date, 1];
        }

        return [$date, count((new Range($rule->getPeriod(), $date))->getSubperiods())];
    }

    /**
     * Separated so a unit test can evaluate without a database. Roll-ups are left out: their
     * archives already add up their child websites.
     *
     * @return int[]
     */
    protected function getAllSiteIds(): array
    {
        $rows = Db::fetchAll('SELECT idsite FROM ' . Common::prefixTable('site') . ' WHERE type <> ?', ['rollup']);

        return array_map('intval', array_column($rows, 'idsite'));
    }

    /**
     * The tables for each website and period, from what {@link Archive::getDataTableFromNumeric()}
     * returns: a table, or maps of tables indexed by website and by date when there are several.
     *
     * @param DataTable|DataTable\Map $table
     * @return iterable<array{0: string, 1: DataTable}>
     */
    private function getTablesWithPeriod($table, string $period = ''): iterable
    {
        if (!$table instanceof DataTable\Map) {
            yield [$period, $table];

            return;
        }

        $isIndexedByDate = 'date' === $table->getKeyName();
        foreach ($table->getDataTables() as $key => $child) {
            yield from $this->getTablesWithPeriod($child, $isIndexedByDate ? (string) $key : $period);
        }
    }
}
