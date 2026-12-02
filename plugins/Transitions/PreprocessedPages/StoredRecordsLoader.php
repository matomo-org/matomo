<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Transitions\PreprocessedPages;

use Piwik\Archive\ArchiveInvalidator;
use Piwik\ArchiveProcessor\Parameters;
use Piwik\ArchiveProcessor\Rules;
use Piwik\Cache;
use Piwik\Concurrency\Lock;
use Piwik\Concurrency\LockBackend;
use Piwik\Config\GeneralConfig;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Log\LoggerInterface;
use Piwik\Period;
use Piwik\Period\Range;
use Piwik\Plugins\PrivacyManager\PrivacyManager;
use Piwik\Plugins\Transitions\RecordBuilders\PageTransitions;
use Piwik\Segment;
use Piwik\Site;

/**
 * Loads the stored records of a pre-processed page for a request, refreshing or building day records where allowed:
 *
 * - A selected page's records of today, or of yesterday until it is archived again, that were built before the day
 *   ended and are older than `preprocessed_refresh_after` are rebuilt for that page only. A longer period holding such
 *   a day is summed from its subperiods instead of its own archive, unless a past day of it without records may have
 *   had visits: then its own archive is used as it is.
 * - Without cron archiving, a requested single day without records is built for a selected page, and a longer period
 *   without records is summed from the stored records of its subperiods, down to days. Nothing else is built.
 * - Records read from an invalidated archive are never used: a longer period is summed from its subperiods instead,
 *   if none of its past days lacks both records and an archive, and a day is built where one of the above allows it.
 *   Partial archives, like other plugins' ones, are not invalidated by core, so their records are used until a newer
 *   archive of the period replaces them. A day whose logs were deleted is never built. With browser archiving, the
 *   invalidations remembered for the days of the request, for example by the deletion of a data subject's visits,
 *   are applied first.
 *
 * Records are served and built for all visits and pre-processed segments only, as a partial archive of the page's
 * records. At most {@link MAX_SUMMED_PERIODS} periods are summed for a request.
 */
final class StoredRecordsLoader
{
    /**
     * The most periods summed for a request, so a request covering more is answered from the logs.
     */
    public const MAX_SUMMED_PERIODS = 400;

    private const LOCK_NAMESPACE = 'Transitions.buildPreprocessedDay.';

    /**
     * A build lock lasts at least as long as a build isn't tried again, and is extended between the build's steps.
     */
    private const LOCK_TTL_SECONDS = self::MIN_RETRY_AFTER_SECONDS;

    /**
     * The most time limited queries in one build step: the page's log queries.
     */
    private const MAX_QUERIES_PER_BUILD_STEP = 3;

    private const LOCK_POLL_MILLISECONDS = 100;

    /**
     * A build that failed, or didn't finish, isn't tried again for at least this long.
     */
    private const MIN_RETRY_AFTER_SECONDS = 300;

    private const ATTEMPT_CACHE_ID_PREFIX = 'Transitions_buildPreprocessedDay_';

    /**
     * @var array{listed: bool, refreshAfter: int}|null
     */
    private ?array $pageSettings = null;

    public function __construct(
        private readonly StoredRecordsReader $reader,
        private readonly Service $service,
        private readonly PartialArchives $partialArchives,
        private readonly LockBackend $lockBackend,
        private readonly LoggerInterface $logger,
        private readonly int $maxLockWaitMilliseconds = 10000,
        private readonly int $maxSummedPeriods = self::MAX_SUMMED_PERIODS
    ) {
    }

    /**
     * @param list<string> $tableParts the lists and the referrers to read, see {@link Records}
     * @param bool $isPeriodAllowed whether `max_period_allowed` allows the period; if not, only stored data that covers
     *                              it directly or is refreshed is used, so the logs refuse the rest early
     * @return StoredRecords|null null unless stored records cover the whole period
     */
    public function load(int $idSite, Period $period, Segment $segment, int $idPage, array $tableParts, bool $isPeriodAllowed = true): ?StoredRecords
    {
        $this->pageSettings = null;
        $periods = $period instanceof Range ? array_values($period->getSubperiods()) : [$period];
        if (count($periods) > $this->maxSummedPeriods) {
            return null;
        }
        $site = new Site($idSite);
        // records of another segment may predate its last change, as nothing builds them
        if (!Records::isBuiltForSegment($idSite, $segment)) {
            return null;
        }
        $this->applyRememberedInvalidations($site, $periods);

        $records = $this->reader->readSum($idSite, $periods, $segment, $idPage, $tableParts);
        if ($records !== null && !$this->hasOutdatedPeriod($site, $periods, $records->getTsArchivedByPeriod())) {
            return $records;
        }

        $isWithoutCron = ArchivingMode::isWithoutCron($idSite);
        $mayBuildMissing = $isWithoutCron;
        if ($records === null && (!$isWithoutCron || !$isPeriodAllowed)) {
            // only invalidated records are replaced then
            if (empty($this->reader->getCoverageAndInvalidated($idSite, $periods, $segment, $idPage)['invalidated'])) {
                return null;
            }
            $mayBuildMissing = false;
        }

        // removed pages keep their stored records, which are never rebuilt
        if (!$this->isListed($idSite, $idPage)) {
            return $records;
        }

        $mayRefresh = $this->getRefreshAfter($idSite) > 0;
        $mayBuildDay = $mayBuildMissing && !$period instanceof Range && $period->getLabel() === 'day';

        $resolved = $this->resolve($site, $periods, $segment, $idPage, $mayRefresh, $mayBuildDay, $mayBuildMissing, false);
        if ($resolved === null) {
            return $records;
        }

        return $this->reader->readSum($idSite, $resolved, $segment, $idPage, $tableParts) ?? $records;
    }

    /**
     * Returns periods whose stored records cover the given ones, as fresh as allowed, building day records on the way;
     * an invalidated day is covered once it is built again.
     * The subperiods of all periods of one level are looked at together, the longest stored periods first.
     *
     * @param list<Period> $periods
     * @param bool $isWithinOutdatedPeriod whether the periods make up a covered period that is outdated or invalidated:
     *                                     its past days without records may have had no visits, and today and
     *                                     yesterday may be built
     * @param string|null $archivedAt when the outdated period was archived, see {@link resolveUncoveredDays()}
     * @return list<Period>|null null if they can't be covered
     */
    private function resolve(
        Site $site,
        array $periods,
        Segment $segment,
        int $idPage,
        bool $mayRefresh,
        bool $mayBuildDay,
        bool $mayDecompose,
        bool $isWithinOutdatedPeriod,
        ?string $archivedAt = null
    ): ?array {
        if (count($periods) > $this->maxSummedPeriods) {
            return null;
        }

        [
            'coverage' => $coverage,
            'invalidated' => $invalidatedRangeStrings,
        ] = $this->reader->getCoverageAndInvalidated((int) $site->getId(), $periods, $segment, $idPage);
        $invalidatedRangeStrings = array_flip($invalidatedRangeStrings);

        $resolved = [];
        $outdated = [];
        $invalidated = [];
        $uncovered = [];
        $uncoveredDays = [];
        foreach ($periods as $period) {
            $isDay = $period->getLabel() === 'day';

            if (isset($invalidatedRangeStrings[$period->getRangeString()])) {
                if (!$isDay) {
                    $invalidated[] = $period;
                    continue;
                }

                $mayBuild = $mayBuildDay || ($mayRefresh && $this->isTodayOrYesterday($site, $period));
                if (!$mayBuild || !$this->buildDay($site, $period, $segment, $idPage, false)) {
                    return null;
                }
                $resolved[] = $period;
            } elseif (array_key_exists($period->getRangeString(), $coverage)) {
                $tsArchived = $coverage[$period->getRangeString()];
                if ($mayRefresh && $tsArchived !== null && $this->isOutdated($site, $period, $tsArchived)) {
                    if ($isDay) {
                        $this->buildDay($site, $period, $segment, $idPage, true);
                    } else {
                        $outdated[] = $period;
                        continue;
                    }
                }

                $resolved[] = $period;
            } elseif ($isDay && $mayBuildDay) {
                if (!$this->buildDay($site, $period, $segment, $idPage, false)) {
                    return null;
                }
                $resolved[] = $period;
            } elseif ($isDay && $isWithinOutdatedPeriod) {
                $uncoveredDays[] = $period;
            } elseif (!$isDay && ($mayDecompose || $isWithinOutdatedPeriod)) {
                $uncovered[] = $period;
            } else {
                return null;
            }
        }

        if (!empty($uncoveredDays)) {
            $days = $this->resolveUncoveredDays($site, $uncoveredDays, $segment, $idPage, $mayRefresh, $archivedAt);
            if ($days === null) {
                return null;
            }
            $resolved = array_merge($resolved, $days);
        }

        if (!empty($uncovered)) {
            $subperiods = $this->getSubperiods($uncovered);
            if (count($resolved) + count($subperiods) > $this->maxSummedPeriods) {
                return null;
            }

            $subperiods = $this->resolve($site, $subperiods, $segment, $idPage, $mayRefresh, false, $mayDecompose, $isWithinOutdatedPeriod, $archivedAt);
            if ($subperiods === null) {
                return null;
            }
            $resolved = array_merge($resolved, $subperiods);
        }

        if (!empty($invalidated)) {
            // summed from their subperiods, never used as they are
            $subperiods = $this->getSubperiods($invalidated);
            if (count($resolved) + count($subperiods) > $this->maxSummedPeriods) {
                return null;
            }

            $subperiods = $this->resolve($site, $subperiods, $segment, $idPage, $mayRefresh, false, $mayDecompose, true);
            if ($subperiods === null) {
                return null;
            }
            $resolved = array_merge($resolved, $subperiods);
        }

        if (!empty($outdated)) {
            // summed from their subperiods as far as they are stored, else used as they are
            $subperiods = $this->getSubperiods($outdated);
            $outdatedArchivedAt = min(array_map(fn(Period $period): string => (string) $coverage[$period->getRangeString()], $outdated));
            if (count($resolved) + count($subperiods) <= $this->maxSummedPeriods) {
                $subperiods = $this->resolve($site, $subperiods, $segment, $idPage, true, false, $mayDecompose, true, $outdatedArchivedAt);
            } else {
                $subperiods = null;
            }
            $resolved = array_merge($resolved, $subperiods ?? $outdated);
        }

        return $resolved;
    }

    /**
     * Days without records of an outdated or invalidated period: today and yesterday are built, past days are left out
     * when they had no visits. That is known when the day's archive has none, or, as archiving skips a day without
     * visits, when the day has no archive but had ended when the outdated period holding it was archived. A day
     * without an archive is unknown otherwise, for example as it wasn't archived yet.
     *
     * @param list<Period> $days
     * @param string|null $archivedAt the UTC time the outdated period was archived, null if unknown
     * @return list<Period>|null the days to sum, or null if a day with visits, or an unknown one, has no records
     */
    private function resolveUncoveredDays(Site $site, array $days, Segment $segment, int $idPage, bool $mayRefresh, ?string $archivedAt): ?array
    {
        $visits = $this->reader->getVisits((int) $site->getId(), $days, $segment);

        $toBuild = [];
        foreach ($days as $day) {
            $visitsOfDay = $visits[$day->getRangeString()] ?? null;
            if ($this->isTodayOrYesterday($site, $day)) {
                $toBuild[] = $day;
            } elseif ($visitsOfDay === null ? !$this->hadEndedAt($site, $day, $archivedAt) : $visitsOfDay > 0) {
                return null;
            }
        }

        foreach ($toBuild as $day) {
            if (!$mayRefresh || !$this->buildDay($site, $day, $segment, $idPage, false)) {
                return null;
            }
        }

        return $toBuild;
    }

    private function hadEndedAt(Site $site, Period $day, ?string $time): bool
    {
        $dayEnd = $day->getDateEnd()->setTimezone($site->getTimezone())->getEndOfDay()->getTimestamp();

        return $time !== null && $dayEnd < Date::factory($time)->getTimestamp();
    }

    /**
     * Applies the invalidations remembered for the days of the periods, for example after a data subject's visits were
     * deleted, as browser archiving does before it reads archives. They are applied for all segments, as `core:archive`
     * does, so they are forgotten afterwards. Records read from the archives invalidated then are built again where
     * allowed.
     *
     * @param list<Period> $periods
     */
    private function applyRememberedInvalidations(Site $site, array $periods): void
    {
        if (!Rules::isBrowserTriggerEnabled()) {
            return;
        }

        $idSite = (int) $site->getId();
        $invalidator = StaticContainer::get(ArchiveInvalidator::class);

        $dates = [];
        foreach (array_keys($invalidator->getRememberedArchivedReportsThatShouldBeInvalidated($idSite)) as $dateString) {
            $date = Date::factory((string) $dateString);
            foreach ($periods as $period) {
                if (!$date->isEarlier($period->getDateStart()) && !$date->isLater($period->getDateEnd())) {
                    $dates[$date->toString()] = $date;
                    break;
                }
            }
        }
        if (empty($dates)) {
            return;
        }

        try {
            $invalidator->markArchivesAsInvalidated([$idSite], array_values($dates), false);
        } finally {
            Site::clearCache();
        }
    }

    /**
     * @param list<Period> $periods
     * @param array<string, string> $tsArchivedByPeriod
     */
    private function hasOutdatedPeriod(Site $site, array $periods, array $tsArchivedByPeriod): bool
    {
        foreach ($periods as $period) {
            $tsArchived = $tsArchivedByPeriod[$period->getRangeString()] ?? null;
            if ($tsArchived !== null && $this->isOutdated($site, $period, $tsArchived)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Records built before their period ended are outdated once older than the refresh time, if the period holds today
     * or yesterday, the days that can be rebuilt in a request.
     */
    private function isOutdated(Site $site, Period $period, string $tsArchived): bool
    {
        if (!$this->holdsTodayOrYesterday($site, $period)) {
            return false;
        }

        $timezone = $site->getTimezone();
        $archivedAt = Date::factory($tsArchived)->getTimestamp();
        $periodEnd = $period->getDateEnd()->setTimezone($timezone)->getEndOfDay()->getTimestamp();
        $refreshAfter = $this->getRefreshAfter((int) $site->getId());

        return $refreshAfter > 0
            && $archivedAt < $periodEnd
            && Date::now()->getTimestamp() - $archivedAt > $refreshAfter;
    }

    private function holdsTodayOrYesterday(Site $site, Period $period): bool
    {
        $today = Date::factory('now', $site->getTimezone())->toString();
        $yesterday = Date::factory($today)->subDay(1)->toString();

        return $period->getDateStart()->toString() <= $today && $period->getDateEnd()->toString() >= $yesterday;
    }

    private function isTodayOrYesterday(Site $site, Period $day): bool
    {
        return $day->getLabel() === 'day' && $this->holdsTodayOrYesterday($site, $day);
    }

    /**
     * Builds the page's day records unless another request does or did meanwhile. A request doesn't wait for another
     * one building the same records, nor for a build that failed or was cut off recently: it uses the stored records,
     * else the logs. It waits for the lock only while another request checks the records before building. Older
     * records of the page built alone are deleted once the new ones are written. A day whose logs were deleted isn't
     * built, so its stored records stay.
     *
     * @param bool $isRefresh whether existing records are rebuilt, else missing ones are built
     * @return bool whether the records exist now, or, for a refresh, whether stored records may be served
     */
    private function buildDay(Site $site, Period $day, Segment $segment, int $idPage, bool $isRefresh): bool
    {
        $idSite = (int) $site->getId();
        $today = Date::factory('now', $site->getTimezone())->toString();
        if (!$this->isListed($idSite, $idPage) || $day->getDateStart()->toString() > $today) {
            return false;
        }

        // as core skips invalidating such a day, see ArchiveInvalidator
        $purgeDataSettings = PrivacyManager::getPurgeDataSettings();
        $logsDeletedDays = (int) $purgeDataSettings['delete_logs_older_than'];
        if (
            !empty($purgeDataSettings['delete_logs_enable'])
            && $logsDeletedDays > 0
            && $day->getDateStart()->isEarlier(Date::factory('today')->subDay($logsDeletedDays))
        ) {
            return $isRefresh;
        }

        // all queries, the visits of the day too, get the time limit of the report's log queries, and the lock
        // outlasts the queries of a step
        $timeLimit = GeneralConfig::getFloatConfigValue('live_query_max_execution_time', -1.0);
        $lockTtl = max(self::LOCK_TTL_SECONDS, (int) ceil(self::MAX_QUERIES_PER_BUILD_STEP * $timeLimit) + 60);

        $lock = new Lock($this->lockBackend, self::LOCK_NAMESPACE);
        $lockId = $idSite . '.' . $idPage . '.' . $day->getDateStart()->toString() . '.' . $segment->getHash();
        $cache = Cache::getLazyCache();
        $attemptId = self::ATTEMPT_CACHE_ID_PREFIX . md5($lockId);

        // a build that failed, or was cut off, is not tried again by every request, and its lock, which a killed
        // build leaves behind, is not waited for
        if ($this->hasFailedRecently($attemptId) || !$this->acquireLock($lock, $lockId, $lockTtl)) {
            return $isRefresh;
        }

        try {
            // another request may have built them while this one waited
            $coverage = $this->reader->getCoverage($idSite, [$day], $segment, $idPage);
            $tsArchived = $coverage[$day->getRangeString()] ?? null;
            if ($tsArchived !== null && (!$isRefresh || !$this->isOutdated($site, $day, $tsArchived))) {
                return true;
            }

            // another request's build may have failed while this one waited
            if ($this->hasFailedRecently($attemptId)) {
                return $isRefresh;
            }
            $cache->save($attemptId, 1, max(self::MIN_RETRY_AFTER_SECONDS, $this->getRefreshAfter($idSite)));

            $idArchive = $this->archiveDay($site, $day, $segment, $idPage, $timeLimit, fn() => $lock->extendLock($lockTtl));
            $cache->delete($attemptId);

            $this->partialArchives->deleteOlderPartialArchivesOfPage($idSite, $day, $segment, $idPage, $idArchive);
        } catch (\Throwable $e) {
            // the stored records, if any, are served as they are
            $this->logger->warning('Could not build the pre-processed Transitions records of a page: {exception}', ['exception' => $e]);

            return $isRefresh;
        } finally {
            $lock->unlock();
        }

        return true;
    }

    /**
     * Writes a partial archive with the page's day records, built from the logs.
     *
     * @param callable(): mixed $extendLock called before each step after the first
     * @return int the idarchive
     */
    private function archiveDay(Site $site, Period $day, Segment $segment, int $idPage, float $timeLimit, callable $extendLock): int
    {
        $idSite = (int) $site->getId();
        $daySegment = new Segment(
            $segment->getOriginalString(),
            [$idSite],
            $day->getDateTimeStart()->setTimezone($site->getTimezone()),
            $day->getDateTimeEnd()->setTimezone($site->getTimezone())
        );

        $params = new Parameters($site, $day, $daySegment);
        $params->setRequestedPlugin('Transitions');
        $params->setArchiveOnlyReport(Records::getRebuildReportName($idPage));

        $idArchive = 0;
        PageTransitions::executeWithTimeLimit($timeLimit, function () use ($params, $timeLimit, $extendLock, &$idArchive): void {
            $archiver = new TimeLimitedPluginsArchiver($params, $timeLimit);
            $metrics = $archiver->callAggregateCoreMetrics();
            $extendLock();
            // a day without visits gets records too, so it counts as covered
            $archiver->callAggregateAllPlugins($metrics['nb_visits'], $metrics['nb_visits_converted'], true);
            $extendLock();
            $idArchive = (int) $archiver->finalizeArchive();
        });

        return $idArchive;
    }

    /**
     * Whether a build failed, or was cut off, within the time it isn't tried again.
     *
     * @phpstan-impure as other requests change it
     */
    private function hasFailedRecently(string $attemptId): bool
    {
        return Cache::getLazyCache()->contains($attemptId);
    }

    private function acquireLock(Lock $lock, string $lockId, int $ttl): bool
    {
        $waited = 0;
        while (!$lock->acquireLock($lockId, $ttl)) {
            if ($waited >= $this->maxLockWaitMilliseconds) {
                return false;
            }

            usleep(self::LOCK_POLL_MILLISECONDS * 1000);
            $waited += self::LOCK_POLL_MILLISECONDS;
        }

        return true;
    }

    private function isListed(int $idSite, int $idPage): bool
    {
        return $this->getPageSettings($idSite, $idPage)['listed'];
    }

    private function getRefreshAfter(int $idSite): int
    {
        if ($this->pageSettings !== null) {
            return $this->pageSettings['refreshAfter'];
        }

        return $this->service->getRefreshAfter($idSite);
    }

    /**
     * @return array{listed: bool, refreshAfter: int}
     */
    private function getPageSettings(int $idSite, int $idPage): array
    {
        if ($this->pageSettings === null) {
            $this->pageSettings = [
                'listed' => in_array($idPage, $this->service->getPageIds($idSite), true),
                'refreshAfter' => $this->service->getRefreshAfter($idSite),
            ];
        }

        return $this->pageSettings;
    }

    /**
     * @param list<Period> $periods
     * @return list<Period>
     */
    private function getSubperiods(array $periods): array
    {
        $subperiods = [];
        foreach ($periods as $period) {
            foreach ($period->getSubperiods() as $subperiod) {
                $subperiods[] = $subperiod;
            }
        }

        return $subperiods;
    }
}
