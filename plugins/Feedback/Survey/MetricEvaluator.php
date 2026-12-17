<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\Survey;

use Piwik\Access;
use Piwik\Archive;
use Piwik\Archive\ArchiveState;
use Piwik\Concurrency\Lock;
use Piwik\Concurrency\LockBackend;
use Piwik\DataTable;
use Piwik\Date;
use Piwik\Log\LoggerInterface;
use Piwik\Period\Range;
use Piwik\Plugins\SitesManager\API as SitesManagerApi;

/**
 * Evaluates the stored campaigns' metric rules against the archives already stored, and keeps
 * whether each campaign matched in {@link MetricResults} for {@link CampaignSelector}.
 *
 * Runs once after each successful refresh of the campaign list, from the scheduled tasks or the
 * refresh command, and again from the hourly scheduled task when that evaluation did not finish,
 * never from a page load, and in one process at a time. It never starts archiving: a rule whose data
 * has not been archived does not match.
 *
 * A total is the sum over every website and every period the rule's date covers, of the archives
 * that are complete, and it needs at least one. An archive that is not complete, ie invalidated or
 * written before its period ended, adds nothing, like a website or period without an archive: Matomo
 * stores none for a website without visits, nor some records (eg conversions) when they would be 0.
 * Missing data can so only lower a total, and a rule only has a minimum, so it can never make a rule
 * match.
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

    /**
     * Distinct totals one evaluation reads at most, so the number of campaigns cannot make it
     * unbounded either. A rule needing a further total does not match.
     */
    private const MAX_TOTALS_PER_EVALUATION = 20;

    /**
     * Seconds one evaluation reads archives for at most, so the number of websites cannot make it
     * unbounded either. A rule needing a total not read by then does not match.
     */
    private const TIME_BUDGET_SECONDS = 300;

    /**
     * Seconds kept back from PHP's time limit, when one applies, for the archive query still running
     * at the deadline and for saving the results.
     */
    private const TIME_LIMIT_MARGIN_SECONDS = 30;

    private const OUT_OF_TIME = 'the time budget ran out';

    private const LOCK_NAME = 'FeedbackSurveyMetricEvaluation';

    // renewed after every archive query; shorter than the retry delay, so the lock of a process that died
    // has expired by the time its evaluation is retried
    private const LOCK_TTL_SECONDS = MetricResults::RETRY_AFTER_SECONDS / 2;

    private CampaignStore $store;
    private MetricResults $results;
    private Cohort $cohort;
    private CampaignSelector $selector;
    private LoggerInterface $logger;
    private LockBackend $lockBackend;

    private ?Lock $lock = null;

    /**
     * @var array<string, float|null> by {@link MetricRule::getTotalKey()}, for one evaluation
     */
    private array $totals = [];

    /**
     * @var int[]|null loaded by the first rule read in an evaluation
     */
    private ?array $idSites = null;

    private int $deadline = 0;

    /**
     * @var array<string, string> why each total a rule needed was not read, by total key
     */
    private array $notRead = [];

    public function __construct(
        CampaignStore $store,
        MetricResults $results,
        Cohort $cohort,
        CampaignSelector $selector,
        LoggerInterface $logger,
        LockBackend $lockBackend
    ) {
        $this->store = $store;
        $this->results = $results;
        $this->cohort = $cohort;
        $this->selector = $selector;
        $this->logger = $logger;
        $this->lockBackend = $lockBackend;
    }

    /**
     * Never throws: it runs from the refresh, which must not fail because of it. When an error stops it
     * or another process takes its lock, no result is stored for the current list, so no campaign with
     * metric rules matches. A rule needing a total it has no time or allowance left to read does not
     * match until the list is next refreshed.
     *
     * @param bool $onlyIfStillNeeded evaluate only when {@link MetricResults::needsEvaluation()} still
     *                                holds once no other process is evaluating
     */
    public function evaluate(bool $onlyIfStillNeeded = false): void
    {
        // totals cover every website, whoever's request runs the scheduled task or the refresh
        Access::doAsSuperUser(function () use ($onlyIfStillNeeded): void {
            $this->evaluateStoredList($onlyIfStillNeeded);
        });
    }

    private function evaluateStoredList(bool $onlyIfStillNeeded): void
    {
        $this->totals = [];
        $this->notRead = [];
        $this->idSites = null;
        $this->deadline = $this->getDeadline();

        try {
            // a request this close to PHP's time limit leaves the evaluation, and its attempt, to a later run
            if ($this->isOutOfTime()) {
                $this->logger->info('Survey campaign metric rules were not evaluated, as too little time was left before the PHP time limit');

                return;
            }

            // an evaluation still running elsewhere is not repeated: the next hourly check picks up a list
            // it leaves unevaluated
            $this->lock = new Lock($this->lockBackend, self::LOCK_NAME);
            if (!$this->lock->acquireLock('', self::LOCK_TTL_SECONDS)) {
                return;
            }

            // read again under the lock: another process may have stored a list or finished its evaluation
            // since this one last read them
            $this->store->clearCache();
            $this->results->clearCache();
            $refreshedAt = $this->store->getRefreshedAt();
            // without internet features the store returns no campaigns, so results would be saved
            // for an empty list under the stored list's refreshedAt
            if (
                null === $refreshedAt
                || !$this->store->isInternetEnabled()
                || ($onlyIfStillNeeded && !$this->results->needsEvaluation())
            ) {
                return;
            }

            // also clears the results: two refreshes within one second share a refreshedAt, and results
            // of the earlier list must not outlive a failed evaluation of the later one
            $this->results->start($refreshedAt);

            $results = [];
            foreach ($this->store->getCampaigns() as $campaign) {
                $rules = $campaign['metrics'] ?? null;
                if (null === $rules || [] === $rules) {
                    continue;
                }

                // a campaign this installation never selects needs no reading
                $results[(string) $campaign['id']] = $this->cohort->includes($campaign)
                    && $this->selector->matchesInstanceType($campaign)
                    && $this->matchesAll($rules);

                // a read outlasted the lock, so another process may be evaluating this list now
                if (!$this->lock->isLocked()) {
                    return;
                }
            }

            $this->logTotalsNotRead();

            // a list stored meanwhile has its own evaluation, whose results these must not replace
            $this->store->clearCache();
            if ($this->store->getRefreshedAt() === $refreshedAt) {
                $this->results->save($results, $refreshedAt);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Could not evaluate the survey campaign metrics: {message}', [
                'message' => $e->getMessage(),
                'ignoreInScreenWriter' => true,
            ]);
        } finally {
            $this->totals = [];
            if (null !== $this->lock) {
                try {
                    $this->lock->unlock();
                } catch (\Throwable $e) {
                    // the lock expires on its own after LOCK_TTL_SECONDS
                    $this->logger->warning('Could not release the survey campaign evaluation lock: {message}', [
                        'message' => $e->getMessage(),
                        'ignoreInScreenWriter' => true,
                    ]);
                }
                $this->lock = null;
            }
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
                if (count($this->totals) >= self::MAX_TOTALS_PER_EVALUATION) {
                    $this->notRead[$key] = 'the limit of totals per evaluation was reached';
                    return false;
                }

                if ($this->isOutOfTime()) {
                    $this->notRead[$key] = self::OUT_OF_TIME;
                    return false;
                }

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

        $lastTableId = DataTable\Manager::getInstance()->getMostRecentTableId();

        try {
            [$dates, $periodCount] = $this->resolveDates($rule);
            $sitesPerQuery = max(1, min(static::SITES_PER_QUERY, intdiv(self::TABLES_PER_QUERY, $periodCount)));

            foreach (array_chunk($idSites, $sitesPerQuery) as $i => $chunk) {
                // checked before a further chunk, not after the last, so a total read in full is kept;
                // matchesAll() checks before the first
                if (0 < $i && $this->isOutOfTime()) {
                    $this->notRead[$rule->getTotalKey()] = self::OUT_OF_TIME;
                    return null;
                }

                if (!$this->lock->extendLock(self::LOCK_TTL_SECONDS)) {
                    // without the lock, the evaluation stops after this campaign, see evaluateStoredList()
                    return null;
                }

                $archive = Archive::build($chunk, $rule->getPeriod(), $dates);
                if (!$archive instanceof Archive) {
                    // a query from a replaced archive query factory cannot be kept from archiving
                    return null;
                }
                $archive->forceFetchingWithoutLaunchingArchiving();

                foreach ($this->getTablesWithPeriod($archive->getDataTableFromNumeric([$rule->getRecordName()])) as [$period, $table]) {
                    $state = $table->getMetadata(DataTable::ARCHIVE_STATE_METADATA_NAME);
                    // also when there is no archive for this website and period, whose state is empty
                    if (ArchiveState::COMPLETE !== $state) {
                        continue;
                    }

                    $row = $table->getFirstRow();
                    $value = $row ? $row->getColumn($rule->getRecordName()) : false;
                    $total += is_numeric($value) ? (float) $value : 0.0;
                    $periodsWithArchive[$period] = true;
                }

                DataTable\Manager::getInstance()->deleteAll($lastTableId);
            }
        } catch (\Zend_Db_Exception | \PDOException $e) {
            // a database error may be brief, so the evaluation is left unfinished to be retried
            throw $e;
        } catch (\Exception $e) {
            // eg a date Matomo does not accept, or a record of a deactivated plugin
            $this->logger->debug('Could not read a survey campaign metric: {message}', ['message' => $e->getMessage()]);
            $this->notRead[$rule->getTotalKey()] = 'reading it failed';

            return null;
        } finally {
            DataTable\Manager::getInstance()->deleteAll($lastTableId);
        }

        if ([] === $periodsWithArchive) {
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

    private function logTotalsNotRead(): void
    {
        if ([] === $this->notRead) {
            return;
        }

        $this->logger->info('{count} survey campaign metric totals were not read, so their rules do not match: {reasons}', [
            'count' => count($this->notRead),
            'reasons' => implode(', ', array_unique($this->notRead)),
        ]);
    }

    private function isOutOfTime(): bool
    {
        return Date::getNowTimestamp() >= $this->deadline;
    }

    private function getDeadline(): int
    {
        $now = Date::getNowTimestamp();
        $deadline = $now + self::TIME_BUDGET_SECONDS;

        $secondsLeft = $this->getSecondsLeftBeforeTimeLimit();
        if (null !== $secondsLeft) {
            $deadline = min($deadline, $now + $secondsLeft - self::TIME_LIMIT_MARGIN_SECONDS);
        }

        return $deadline;
    }

    /**
     * Separated so a test can set a time limit. Null when PHP has none, as under the CLI.
     */
    protected function getSecondsLeftBeforeTimeLimit(): ?int
    {
        $limit = (int) ini_get('max_execution_time');
        if ($limit <= 0) {
            return null;
        }

        return $limit - (time() - (int) ($_SERVER['REQUEST_TIME'] ?? time()));
    }

    /**
     * Separated so a unit test can evaluate without a database. Roll-ups are left out: their
     * archives already add up their child websites.
     *
     * Read through the API, which keeps every website in {@link \Piwik\Site}'s cache with one query:
     * reading archives would otherwise load each website on its own.
     *
     * @return int[]
     */
    protected function getAllSiteIds(): array
    {
        $sites = SitesManagerApi::getInstance()->getAllSites();

        $idSites = [];
        foreach ($sites as $site) {
            if ('rollup' !== $site['type']) {
                $idSites[] = (int) $site['idsite'];
            }
        }

        return $idSites;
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
