<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\DataAccess;

use Exception;
use Piwik\Archive\ArchiveInvalidator;
use Piwik\ArchiveProcessor\LoaderLock;
use Piwik\ArchiveProcessor\Parameters;
use Piwik\ArchiveProcessor\Rules;
use Piwik\Common;
use Piwik\Config\GeneralConfig;
use Piwik\Container\StaticContainer;
use Piwik\CronArchive\ArchiveFilter;
use Piwik\Date;
use Piwik\Db;
use Piwik\Db\Schema;
use Piwik\DbHelper;
use Piwik\Period;
use Piwik\Piwik;
use Piwik\Segment;
use Piwik\Sequence;
use Piwik\SettingsServer;
use Piwik\Site;
use Piwik\Log\LoggerInterface;

/**
 * Cleans up outdated archives
 */
class Model
{
    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?: StaticContainer::get(LoggerInterface::class);
    }

    /**
     * Returns the archives IDs that have already been invalidated and have been since re-processed.
     *
     * These archives { archive name (includes segment hash) , idsite, date, period } will be deleted.
     * Partial archives of a plugin that a newer usable archive for all plugins replaces are returned too.
     *
     * @param string $archiveTable
     * @param bool $setGroupContentMaxLen for tests only
     * @return string[]
     * @throws Exception
     */
    public function getInvalidatedArchiveIdsSafeToDelete($archiveTable, $setGroupContentMaxLen = true)
    {
        if ($setGroupContentMaxLen) {
            try {
                Db::get()->query('SET SESSION group_concat_max_len=' . (128 * 1024));
            } catch (\Exception $ex) {
                $this->logger->info("Could not set group_concat_max_len MySQL session variable.");
            }
        }

        $sql = "SELECT idsite, date1, date2, period, name,
                       " . Schema::getInstance()->getGroupConcatSql("CONCAT(idarchive, '.', value)", 'ts_archived DESC, idarchive DESC') . " as archives
                  FROM `$archiveTable`
                 WHERE name LIKE 'done%'
                   AND `value` NOT IN (" . ArchiveWriter::DONE_ERROR . ", " . ArchiveWriter::DONE_ERROR_INVALIDATED . ")
              GROUP BY idsite, date1, date2, period, name HAVING count(*) > 1";

        $archiveIds = array();

        $rows = Db::fetchAll($sql);
        foreach ($rows as $row) {
            $duplicateArchives = explode(',', $row['archives']);

            // do not consider purging partial archives, if they are the latest archive,
            // and we don't want to delete the latest archive if it is usable
            while (!empty($duplicateArchives)) {
                $pair = $duplicateArchives[0];
                if ($this->isCutOffGroupConcatResult($pair)) { // can occur if the GROUP_CONCAT value is cut off
                    break;
                }

                [$idarchive, $value] = explode('.', $pair);

                array_shift($duplicateArchives);

                if ($value != ArchiveWriter::DONE_PARTIAL) {
                    break;
                }
            }

            // if there is more than one archive, the older invalidated ones can be deleted
            if (!empty($duplicateArchives)) {
                foreach ($duplicateArchives as $pair) {
                    if ($this->isCutOffGroupConcatResult($pair)) {
                        $this->logger->info("GROUP_CONCAT cut off the query result, you may have to purge archives again.");
                        break;
                    }

                    [$idarchive, $value] = explode('.', $pair);
                    $archiveIds[] = $idarchive; // does not matter what the value is, the latest is usable so older archives can be purged
                }
            }
        }

        // and the partial archives that a newer archive for all plugins replaces
        $partialArchiveIds = $this->getPartialArchiveIdsOlderThanUsableFullArchive($archiveTable);

        return array_values(array_unique(array_merge($archiveIds, $partialArchiveIds)));
    }

    /**
     * Partial archives of a plugin (done<hash>.<Plugin>) are read only until a newer usable archive for all plugins
     * (done<hash>) exists for the same site, period and segment, see ArchiveSelector. Older ones are not read again.
     *
     * @return string[]
     */
    private function getPartialArchiveIdsOlderThanUsableFullArchive(string $archiveTable): array
    {
        $usableValues = implode(',', [ArchiveWriter::DONE_OK, ArchiveWriter::DONE_OK_TEMPORARY, ArchiveWriter::DONE_INVALIDATED]);

        $sql = "SELECT DISTINCT partial.idarchive
                  FROM `$archiveTable` partial
                  JOIN `$archiveTable` fullarchive
                    ON fullarchive.idsite = partial.idsite
                   AND fullarchive.date1 = partial.date1
                   AND fullarchive.date2 = partial.date2
                   AND fullarchive.period = partial.period
                   AND fullarchive.name = SUBSTRING_INDEX(partial.name, '.', 1)
                   AND fullarchive.value IN ($usableValues)
                   AND fullarchive.ts_archived > partial.ts_archived
                   AND fullarchive.idarchive > partial.idarchive
                 WHERE partial.name LIKE 'done%.%'
                   AND partial.value = " . ArchiveWriter::DONE_PARTIAL;

        return array_map('strval', array_column(Db::fetchAll($sql), 'idarchive'));
    }

    public function updateArchiveAsInvalidated(
        ?string $archiveTable,
        $idSites,
        $allPeriodsToInvalidate,
        ?Segment $segment = null,
        bool $forceInvalidateNonexistentRanges = false,
        ?string $name = null,
        bool $doNotCreateInvalidations = false
    ) {
        if (empty($idSites)) {
            return 0;
        }

        $periodCondition = '';
        if (!empty($allPeriodsToInvalidate)) {
            $periodCondition .= " AND (";

            $isFirst = true;
            /** @var Period $period */
            foreach ($allPeriodsToInvalidate as $period) {
                if ($isFirst) {
                    $isFirst = false;
                } else {
                    $periodCondition .= " OR ";
                }

                if ($period->getLabel() == 'range') { // for ranges, we delete all ranges that contain the given date(s)
                    $periodCondition .= "(period = " . (int)$period->getId()
                        . " AND date2 >= '" . $period->getDateStart()->getDatetime()
                        . "' AND date1 <= '" . $period->getDateEnd()->getDatetime() . "')";
                } else {
                    $periodCondition .= "(period = " . (int)$period->getId()
                        . " AND date1 = '" . $period->getDateStart()->getDatetime() . "'"
                        . " AND date2 = '" . $period->getDateEnd()->getDatetime() . "')";
                }
            }
            $periodCondition .= ")";
        }
        if (!empty($name)) {
            if (str_contains($name, '.')) {
                [$plugin, $name] = explode('.', $name, 2);
            } else {
                $plugin = $name;
                $name = null;
            }
        }

        $doneFlag = Rules::getDoneFlagArchiveContainsAllPlugins($segment ?: new Segment('', []));

        if (empty($plugin)) {
            if (null === $segment) {
                $nameCondition = "name LIKE '$doneFlag%'"; // invalidate all segments
            } else {
                $nameCondition = "(name = '$doneFlag' OR name LIKE '$doneFlag.%')"; // invalidate specific segment only
            }
        } else {
            if (null === $segment) {
                $nameCondition = "name LIKE '$doneFlag%.$plugin'"; // invalidate all segments for specific plugin
            } else {
                $nameCondition = "name = '$doneFlag.$plugin'"; // invalidate specific segment for specific plugin only
            }
        }

        $idArchives = [];
        $archivesToInvalidate = [];

        // update each archive as invalidated (but only for full archives or plugin archives, not for partial archives.
        // DONE_INVALIDATED also implies that an archive is whole and not partial, and we want to avoid that.)
        if (!empty($archiveTable) && empty($name)) {
            // select all idarchive/name pairs we want to invalidate
            $sql = "SELECT idarchive, idsite, period, date1, date2, `name`, `value`
                      FROM `$archiveTable`
                     WHERE idsite IN (" . implode(',', $idSites) . ") AND value <> " . ArchiveWriter::DONE_PARTIAL
                . $periodCondition
                . " AND $nameCondition";

            $archivesToInvalidate = Db::fetchAll($sql);
            $idArchives = array_column($archivesToInvalidate, 'idarchive');

            if (!empty($idArchives)) {
                $idArchives = array_map('intval', $idArchives);

                // set status to DONE_INVALIDATED for finished archives
                $sql = "UPDATE `$archiveTable` SET `value` = " . ArchiveWriter::DONE_INVALIDATED . " WHERE idarchive IN ("
                    . implode(',', $idArchives) . ") AND value NOT IN (" . ArchiveWriter::DONE_ERROR . ", " . ArchiveWriter::DONE_ERROR_INVALIDATED . ") AND $nameCondition";

                Db::query($sql);

                // set status to DONE_ERROR_INVALIDATED for currently processed archives
                $sql = "UPDATE `$archiveTable` SET `value` = " . ArchiveWriter::DONE_ERROR_INVALIDATED . " WHERE idarchive IN ("
                    . implode(',', $idArchives) . ") AND value = " . ArchiveWriter::DONE_ERROR . " AND $nameCondition";

                Db::query($sql);
            }
        }

        if ($doNotCreateInvalidations) {
            return count($idArchives);
        }

        // we add every archive we need to invalidate + the archives that do not already exist to archive_invalidations.
        // an invalidation that is already queued is not added again. one that is in progress deliberately is, as that
        // run may miss data tracked after it started.
        $archivesToCreateInvalidationRowsFor = [];
        foreach ($archivesToInvalidate as $row) {
            $archivesToCreateInvalidationRowsFor[$row['idsite']][$row['period']][$row['date1']][$row['date2']][$row['name']] = $row['idarchive'];
        }

        $now = Date::now()->getDatetime();

        $existingInvalidations = $this->getExistingInvalidations($idSites, $periodCondition, $nameCondition);

        // invalidations on hold count as existing, they absorb the new ones and must not be dropped as already processed
        Db::query(
            "UPDATE `" . Common::prefixTable('archive_invalidations') . "` SET ts_invalidated = ?
              WHERE idsite IN (" . implode(',', array_map('intval', $idSites)) . ") AND status = ? $periodCondition AND $nameCondition",
            [$now, ArchiveInvalidator::INVALIDATION_STATUS_ON_HOLD]
        );

        $hashesOfAllSegmentsToArchiveInCoreArchive = Rules::getSegmentsToProcess($idSites);
        $hashesOfAllSegmentsToArchiveInCoreArchive = array_map(function ($definition) {
            return Segment::getSegmentHash($definition);
        }, $hashesOfAllSegmentsToArchiveInCoreArchive);


        if (empty($plugin)) {
            $doneFlag = Rules::getDoneFlagArchiveContainsAllPlugins($segment ?: new Segment('', []));
        } else {
            $doneFlag = Rules::getDoneFlagArchiveContainsOnePlugin($segment ?: new Segment('', []), $plugin);
        }

        $dummyArchives = [];
        foreach ($idSites as $idSite) {
            try {
                $siteCreationTime = Site::getCreationDateFor($idSite);
            } catch (\Exception $ex) {
                continue;
            }

            $siteCreationTime = Date::factory($siteCreationTime);
            foreach ($allPeriodsToInvalidate as $period) {
                if (
                    $period->getLabel() == 'range'
                    && !$forceInvalidateNonexistentRanges
                ) {
                    continue; // range
                }

                if ($period->getDateEnd()->isEarlier($siteCreationTime)) {
                    continue; // don't add entries if it is before the time the site was created
                }

                $date1 = $period->getDateStart()->toString();
                $date2 = $period->getDateEnd()->toString();

                // we insert rows for the doneFlag we want to invalidate + any others we invalidated when doing the LIKE above.
                // if we invalidated something in the archive tables, we want to make sure it appears in the invalidation queue,
                // so we'll eventually reprocess it.
                $doneFlagsFound = $archivesToCreateInvalidationRowsFor[$idSite][$period->getId()][$date1][$date2] ?? [];
                $doneFlagsFound = array_keys($doneFlagsFound);
                $doneFlagsToCheck = array_merge([$doneFlag], $doneFlagsFound);
                $doneFlagsToCheck = array_unique($doneFlagsToCheck);

                foreach ($doneFlagsToCheck as $doneFlagToCheck) {
                    $key = $this->makeExistingInvalidationArrayKey($idSite, $date1, $date2, $period->getId(), $doneFlagToCheck, $name);
                    if (!empty($existingInvalidations[$key])) {
                        continue; // avoid adding duplicates where possible
                    }

                    $hash = $this->getHashFromDoneFlag($doneFlagToCheck);
                    if (
                        $doneFlagToCheck != $doneFlag
                        && (empty($hash)
                            || !in_array($hash, $hashesOfAllSegmentsToArchiveInCoreArchive)
                            || str_contains($doneFlagToCheck, '.'))
                    ) {
                        continue; // the done flag is for a segment that is not auto archive or a plugin specific archive, so we don't want to process it.
                    }

                    $idArchive = $archivesToCreateInvalidationRowsFor[$idSite][$period->getId()][$date1][$date2][$doneFlagToCheck] ?? null;

                    $dummyArchives[] = [
                        'idarchive' => $idArchive,
                        'name' => $doneFlagToCheck,
                        'report' => $name,
                        'idsite' => $idSite,
                        'date1' => $period->getDateStart()->getDatetime(),
                        'date2' => $period->getDateEnd()->getDatetime(),
                        'period' => $period->getId(),
                        'ts_invalidated' => $now,
                    ];
                }
            }
        }

        if (!empty($dummyArchives)) {
            $fields = ['idarchive', 'name', 'report', 'idsite', 'date1', 'date2', 'period', 'ts_invalidated'];
            Db\BatchInsert::tableInsertBatch(Common::prefixTable('archive_invalidations'), $fields, $dummyArchives);
        }

        return count($idArchives);
    }

    private function getExistingInvalidations($idSites, $periodCondition, $nameCondition)
    {
        $table = Common::prefixTable('archive_invalidations');

        $idSites = array_map('intval', $idSites);

        $sql = "SELECT idsite, date1, date2, period, name, report, COUNT(*) as `count` FROM `$table`
                 WHERE idsite IN (" . implode(',', $idSites) . ")
                       AND status IN (" . ArchiveInvalidator::INVALIDATION_STATUS_QUEUED . ", " . ArchiveInvalidator::INVALIDATION_STATUS_ON_HOLD . ")
                       $periodCondition AND $nameCondition
              GROUP BY idsite, date1, date2, period, name";
        $rows = Db::fetchAll($sql);

        $invalidations = [];
        foreach ($rows as $row) {
            $key = $this->makeExistingInvalidationArrayKey($row['idsite'], $row['date1'], $row['date2'], $row['period'], $row['name'], $row['report']);
            $invalidations[$key] = $row['count'];
        }
        return $invalidations;
    }

    private function makeExistingInvalidationArrayKey($idSite, $date1, $date2, $period, $name, $report)
    {
        return implode('.', [$idSite, $date1, $date2, $period, $name, $report]);
    }

    /**
     * @param string $archiveTable Prefixed table name
     * @param int[] $idSites
     * @param Period[] $allPeriodsToInvalidate
     * @throws Exception
     */
    public function updateRangeArchiveAsInvalidated($archiveTable, $idSites, $allPeriodsToInvalidate, ?Segment $segment = null): void
    {
        if (empty($idSites)) {
            return;
        }

        $bind = array();

        $periodConditions = array();
        if (!empty($allPeriodsToInvalidate)) {
            foreach ($allPeriodsToInvalidate as $period) {
                $dateConditions = array();

                $dateConditions[] = "(date1 <= ? AND ? <= date2)";
                $bind[] = $period->getDateStart()->getDatetime();
                $bind[] = $period->getDateEnd()->getDatetime();

                $dateConditionsSql = implode(" OR ", $dateConditions);
                $periodConditions[] = "(period = 5 AND ($dateConditionsSql))";
            }
        }

        if (null === $segment) {
            $nameCondition = "name LIKE 'done%'";
        } else {
            $doneFlag = Rules::getDoneFlagArchiveContainsAllPlugins($segment);
            $nameCondition = "(name = '$doneFlag' OR name LIKE '$doneFlag.%')";
        }

        $sql = "SELECT idarchive FROM `$archiveTable` "
             . " WHERE $nameCondition
                   AND idsite IN (" . implode(", ", $idSites) . ")
                   AND (" . implode(" OR ", $periodConditions) . ")";

        $recordsToUpdate = Db::fetchAll($sql, $bind);

        if (empty($recordsToUpdate)) {
            return;
        }

        $idArchives = array_map('intval', array_column($recordsToUpdate, 'idarchive'));

        $updateSql = "UPDATE `$archiveTable` SET value = " . ArchiveWriter::DONE_INVALIDATED
            . " WHERE idarchive IN (" . implode(', ', $idArchives) . ") AND $nameCondition"
            . " AND value NOT IN (" . ArchiveWriter::DONE_ERROR . ", " . ArchiveWriter::DONE_ERROR_INVALIDATED . ", " . ArchiveWriter::DONE_PARTIAL . ")";

        Db::query($updateSql);

        $updateSql = "UPDATE `$archiveTable` SET value = " . ArchiveWriter::DONE_ERROR_INVALIDATED
                   . " WHERE idarchive IN (" . implode(', ', $idArchives) . ") AND $nameCondition AND value = " . ArchiveWriter::DONE_ERROR;

        Db::query($updateSql);
    }

    public function getTemporaryArchivesOlderThan($archiveTable, $purgeArchivesOlderThan)
    {
        $temporaryArchiveValues = [
            ArchiveWriter::DONE_OK_TEMPORARY,
            ArchiveWriter::DONE_ERROR,
            ArchiveWriter::DONE_ERROR_INVALIDATED,
        ];

        $query = "SELECT idarchive FROM `$archiveTable`
                  WHERE name LIKE 'done%'
                        AND ts_archived < ?
                        AND value IN (" . implode(', ', $temporaryArchiveValues) . ")";

        return Db::fetchAll($query, array($purgeArchivesOlderThan));
    }

    public function getArchivesMissingDoneFlag(string $archiveTable): array
    {
        $query = "SELECT DISTINCT idarchive
                    FROM `$archiveTable`
                    WHERE idarchive NOT IN (
                            SELECT DISTINCT idarchive
                            FROM `$archiveTable`
                            WHERE name LIKE 'done%'
                        )";

        return Db::fetchAll($query);
    }

    public function deleteArchivesWithPeriod($numericTable, ?string $blobTable, $period, $date)
    {
        if (SettingsServer::isArchivePhpTriggered()) {
            StaticContainer::get(LoggerInterface::class)->info('deleteArchivesWithPeriod: ' . $numericTable . ' with period = ' . $period . ' and date = ' . $date);
        }

        $query = "DELETE FROM `%s` WHERE period = ? AND ts_archived < ?";
        $bind  = array($period, $date);

        $queryObj = Db::query(sprintf($query, $numericTable), $bind);
        $deletedRows = $queryObj->rowCount();

        if (!empty($blobTable)) {
            try {
                $queryObj = Db::query(sprintf($query, $blobTable), $bind);
                $deletedRows += $queryObj->rowCount();
            } catch (Exception $e) {
                // Individual blob tables could be missing
                $this->logger->debug("Unable to delete archives by period from {blobTable}.", array(
                    'blobTable' => $blobTable,
                    'exception' => $e,
                ));
            }
        }

        return $deletedRows;
    }

    public function deleteArchiveIds($numericTable, ?string $blobTable, $idsToDelete)
    {
        $idsToDelete = array_values($idsToDelete);

        $idsToDelete = array_map('intval', $idsToDelete);
        $query = "DELETE FROM `%s` WHERE idarchive IN (" . implode(',', $idsToDelete) . ")";

        $queryObj = Db::query(sprintf($query, $numericTable), array());
        $deletedRows = $queryObj->rowCount();

        if (!empty($blobTable)) {
            try {
                $queryObj = Db::query(sprintf($query, $blobTable), array());
                $deletedRows += $queryObj->rowCount();
            } catch (Exception $e) {
                // Individual blob tables could be missing
                $this->logger->debug("Unable to delete archive IDs from {blobTable}.", array(
                    'blobTable' => $blobTable,
                    'exception' => $e,
                ));
            }
        }

        return $deletedRows;
    }

    public function deleteOlderArchives(Parameters $params, $name, $tsArchived, $idArchive)
    {
        $dateStart = $params->getPeriod()->getDateStart();
        $dateEnd = $params->getPeriod()->getDateEnd();

        $numericTable = ArchiveTableCreator::getNumericTable($dateStart, false);
        if (empty($numericTable)) {
            return;
        }

        $blobTable = ArchiveTableCreator::getBlobTable($dateStart, false);

        $sql = "SELECT idarchive FROM `$numericTable` WHERE idsite = ? AND date1 = ? AND date2 = ? AND period = ? AND name = ? AND ts_archived <= ? AND idarchive < ?";

        $idArchives = Db::fetchAll($sql, [$params->getSite()->getId(), $dateStart->getDatetime(), $dateEnd->getDatetime(), $params->getPeriod()->getId(), $name, $tsArchived, $idArchive]);
        $idArchives = array_column($idArchives, 'idarchive');
        if (empty($idArchives)) {
            return;
        }

        if (SettingsServer::isArchivePhpTriggered()) {
            StaticContainer::get(LoggerInterface::class)->info('deleteOlderArchives with ' . $params . ', name = ' . $name . ', ts_archived < ' . $tsArchived . ', idarchive < ' . $idArchive);
        }

        $this->deleteArchiveIds($numericTable, $blobTable, $idArchives);
    }

    /**
     * Deletes archives that a complete archive had already replaced at the given time.
     *
     * @internal
     */
    public function deleteArchivesSupersededBefore(Parameters $params, string $name, string $datetime, int $idArchive): void
    {
        $dateStart = $params->getPeriod()->getDateStart();
        $dateEnd = $params->getPeriod()->getDateEnd();

        $numericTable = ArchiveTableCreator::getNumericTable($dateStart, false);
        if (empty($numericTable)) {
            return;
        }

        // Readers may combine a complete archive with newer partial ones, so only a complete archive replaces older rows.
        $sql = "SELECT idarchive, ts_archived FROM `$numericTable`
                 WHERE idsite = ? AND date1 = ? AND date2 = ? AND period = ? AND name = ? AND ts_archived <= ? AND idarchive < ?
                   AND value IN (" . ArchiveWriter::DONE_OK . ', ' . ArchiveWriter::DONE_OK_TEMPORARY . ', ' . ArchiveWriter::DONE_INVALIDATED . ")
              ORDER BY ts_archived DESC, idarchive DESC
                 LIMIT 1";
        $replacement = Db::fetchRow($sql, [$params->getSite()->getId(), $dateStart->getDatetime(), $dateEnd->getDatetime(), $params->getPeriod()->getId(), $name, $datetime, $idArchive]);

        if (!empty($replacement)) {
            $this->deleteOlderArchives($params, $name, $replacement['ts_archived'], $replacement['idarchive']);
        }
    }

    public function getArchiveIdAndVisits(
        $numericTable,
        $idSite,
        $period,
        $dateStartIso,
        $dateEndIso,
        $minDatetimeIsoArchiveProcessedUTC,
        $doneFlags,
        $doneFlagValues = null
    ) {
        $bindSQL = array($idSite,
            $dateStartIso,
            $dateEndIso,
            $period,
        );

        $sqlWhereArchiveName = self::getNameCondition($doneFlags, $doneFlagValues);

        $timeStampWhere = '';
        if ($minDatetimeIsoArchiveProcessedUTC) {
            $timeStampWhere = " AND arc1.ts_archived >= ? ";
            $bindSQL[]      = $minDatetimeIsoArchiveProcessedUTC;
        }

        // NOTE: we can't predict how many segments there will be so there could be lots of nb_visits/nb_visits_converted rows... have to select everything.
        $sqlQuery = "SELECT arc1.idarchive, arc1.value, arc1.name, arc1.ts_archived, arc1.date1 as startDate, arc2.value as " . ArchiveSelector::NB_VISITS_RECORD_LOOKED_UP . ", arc3.value as " . ArchiveSelector::NB_VISITS_CONVERTED_RECORD_LOOKED_UP . "
                     FROM `$numericTable` arc1
                     LEFT JOIN `$numericTable` arc2 on arc2.idarchive = arc1.idarchive and (arc2.name = '" . ArchiveSelector::NB_VISITS_RECORD_LOOKED_UP . "')
                     LEFT JOIN `$numericTable` arc3 on arc3.idarchive = arc1.idarchive and (arc3.name = '" . ArchiveSelector::NB_VISITS_CONVERTED_RECORD_LOOKED_UP . "')
                     WHERE arc1.idsite = ?
                         AND arc1.date1 = ?
                         AND arc1.date2 = ?
                         AND arc1.period = ?
                         AND ($sqlWhereArchiveName)
                         $timeStampWhere
                     ORDER BY arc1.ts_archived DESC, arc1.idarchive DESC";

        $results = Db::fetchAll($sqlQuery, $bindSQL);

        return $results;
    }

    public function createArchiveTable($tableName, $tableNamePrefix)
    {
        $db  = Db::get();
        $sql = DbHelper::getTableCreateSql($tableNamePrefix);

        // replace table name template by real name
        $tableNamePrefix = Common::prefixTable($tableNamePrefix);
        $sql = str_replace($tableNamePrefix, $tableName, $sql);

        // MySQL fails a CREATE TABLE with a deadlock instead of waiting for a concurrent one while the session holds a
        // GET_LOCK, as browser archiving does, so concurrent creations of the same table are serialized
        $lock = new LoaderLock('createArchiveTable.' . $tableName);
        if (!$lock->setLock()) {
            throw new \RuntimeException('Could not acquire lock to create archive table ' . $tableName);
        }

        try {
            $db->query($sql);
        } catch (Exception $e) {
            // accept mysql error 1050: table already exists, throw otherwise
            if (!$db->isErrNo($e, '1050')) {
                throw $e;
            }
        } finally {
            $lock->unLock();
        }

        try {
            if (ArchiveTableCreator::NUMERIC_TABLE === ArchiveTableCreator::getTypeFromTableName($tableName)) {
                $sequence = new Sequence($tableName);
                $sequence->create();
            }
        } catch (Exception $e) {
        }
    }

    public function getInstalledArchiveTables()
    {
        $allArchiveNumeric = Db::get()->fetchCol("SHOW TABLES LIKE '" . Common::prefixTable('archive_numeric%') . "'");
        $allArchiveBlob    = Db::get()->fetchCol("SHOW TABLES LIKE '" . Common::prefixTable('archive_blob%') . "'");

        return array_merge($allArchiveBlob, $allArchiveNumeric);
    }

    public function allocateNewArchiveId($numericTable)
    {
        $sequence  = new Sequence($numericTable);

        try {
            $idarchive = $sequence->getNextId();
        } catch (Exception $e) {
            // edge case: sequence was not found, create it now
            try {
                $sequence->create();
            } catch (Exception $ex) {
                // Ignore duplicate entry error, as that means another request might have already created the sequence
                if (!Db::get()->isErrNo($ex, \Piwik\Updater\Migration\Db::ERROR_CODE_DUPLICATE_ENTRY)) {
                    throw $ex;
                }
            }

            $idarchive = $sequence->getNextId();
        }

        return $idarchive;
    }

    public function updateArchiveStatus($numericTable, $archiveId, $doneFlag, $value)
    {
        Db::query(
            "UPDATE $numericTable SET `value` = ? WHERE idarchive = ? and `name` = ?",
            array($value, $archiveId, $doneFlag)
        );
    }

    public function getArchiveStatus($numericTable, $archiveId, $doneFlag): int
    {
        return (int) Db::fetchOne(
            "SELECT value FROM `$numericTable` WHERE idarchive = ? AND `name` = ?",
            [$archiveId, $doneFlag]
        );
    }

    public function insertRecord($tableName, $fields, $record, $name, $value)
    {
        // duplicate idarchives are Ignored, see https://github.com/piwik/piwik/issues/987
        $schema = Schema::getInstance();
        $query = $schema->getInsertIgnoreSql() . " INTO `$tableName` (" . implode(", ", $fields) . ")
                  VALUES (?,?,?,?,?,?,?,?) " . $schema->getOnDuplicateKeyUpdateSql() . " " . end($fields) . " = ?";

        $bindSql   = $record;
        $bindSql[] = $name;
        $bindSql[] = $value;
        $bindSql[] = $value;

        Db::query($query, $bindSql);

        return true;
    }

    /**
     * Returns the site IDs for invalidated archives in an archive table.
     *
     * @param string $numericTable The numeric table to search through.
     * @return int[]
     */
    public function getSitesWithInvalidatedArchive($numericTable)
    {
        $rows = Db::fetchAll("SELECT DISTINCT idsite FROM `$numericTable` WHERE `name` LIKE 'done%' AND `value` IN ("
            . ArchiveWriter::DONE_INVALIDATED . ")");

        $result = array();
        foreach ($rows as $row) {
            $result[] = $row['idsite'];
        }
        return $result;
    }

    /**
     * Get a list of IDs of archives that don't have any matching rows in the site table.
     * @param string $archiveTableName
     * @return array of IDs
     */
    public function getArchiveIdsForDeletedSites($archiveTableName)
    {
        $sql = "SELECT DISTINCT idsite FROM `$archiveTableName`";
        $rows = Db::getReader()->fetchAll($sql, array());

        if (empty($rows)) {
            return array(); // nothing to delete
        }

        $idSitesUsed = array_column($rows, 'idsite');

        $model = new \Piwik\Plugins\SitesManager\Model();
        $idSitesExisting = $model->getSitesId();

        $deletedSites = array_diff($idSitesUsed, $idSitesExisting);

        if (empty($deletedSites)) {
            return array();
        }
        $deletedSites = array_values($deletedSites);
        $deletedSites = array_map('intval', $deletedSites);

        $sql = "SELECT DISTINCT idarchive FROM `$archiveTableName` WHERE idsite IN (" . implode(',', $deletedSites) . ")";

        $rows = Db::getReader()->fetchAll($sql, array());

        return array_column($rows, 'idarchive');
    }

    /**
     * Get a list of IDs of archives with segments that no longer exist in the DB. Excludes temporary archives that
     * may still be in use, as specified by the $oldestToKeep passed in.
     * @param string $archiveTableName
     * @param array $segments  List of segments to match against
     * @param string $oldestToKeep Datetime string
     * @return int[] List of idarchive values.
     */
    public function getArchiveIdsForSegments($archiveTableName, array $segments, $oldestToKeep)
    {
        $segmentClauses = [];
        foreach ($segments as $segment) {
            if (!empty($segment['definition'])) {
                $segmentClauses[] = $this->getDeletedSegmentWhereClause($segment);
            }
        }

        if (empty($segmentClauses)) {
            return array();
        }

        $segmentClauses = implode(' OR ', $segmentClauses);

        $sql = 'SELECT idarchive FROM `' . $archiveTableName . '`'
            . ' WHERE ts_archived < ?'
            . ' AND (' . $segmentClauses . ')';

        $rows = Db::fetchAll($sql, array($oldestToKeep));

        return array_column($rows, 'idarchive');
    }

    private function getDeletedSegmentWhereClause(array $segment)
    {
        $idSite = (int)$segment['enable_only_idsite'];
        $segmentHash = $segment['hash'] ?? '';
        // Valid segment hashes are md5 strings - confirm that it is one, so it is safe for SQL injection and
        // the name clause below can only match the done flag of this one segment
        if (strlen($segmentHash) !== 32 || !ctype_xdigit($segmentHash)) {
            throw new Exception($segmentHash . ' expected to be an md5 hash');
        }

        $nameClause = 'name LIKE "done' . $segmentHash . '%"';
        $idSiteClause = '';
        // Only 0 (or NULL) means the segment was enabled for all websites. Every other value is applied as
        // a site restriction.
        if ($idSite !== 0) {
            $idSiteClause = ' AND idsite = ' . $idSite;
        } elseif (! empty($segment['idsites_to_preserve'])) {
            // A segment for all sites was deleted, but there are segments for a single site with the same definition
            $idSitesToPreserve = array_map('intval', $segment['idsites_to_preserve']);
            $idSiteClause = ' AND idsite NOT IN (' . implode(',', $idSitesToPreserve) . ')';
        }

        return "($nameClause $idSiteClause)";
    }

    /**
     * Returns the SQL condition used to find successfully completed archives that
     * this instance is querying for.
     */
    private static function getNameCondition($doneFlags, $possibleValues)
    {
        $allDoneFlags = "'" . implode("','", $doneFlags) . "'";

        // create the SQL to find archives that are DONE
        $result = "((arc1.name IN ($allDoneFlags))";

        if (!empty($possibleValues)) {
            $result .= " AND (arc1.value IN (" . implode(',', $possibleValues) . ")))";
        }
        $result .= ')';

        return $result;
    }

    /**
     * Marks an archive as in progress if it has not been already. This method must be thread
     * safe.
     */
    public function startArchive($invalidation)
    {
        $table = Common::prefixTable('archive_invalidations');

        // set archive value to in progress if not set already
        $sql = "UPDATE `$table` SET `status` = ?, `processing_host` = ?, `process_id` = ?, `ts_started` = ? WHERE `idinvalidation` = ? AND `status` = ?";
        $bind = [
            ArchiveInvalidator::INVALIDATION_STATUS_IN_PROGRESS,
            gethostname() ?: null,
            Common::getProcessId(),
            Date::now()->getDatetime(),
            $invalidation['idinvalidation'],
            ArchiveInvalidator::INVALIDATION_STATUS_QUEUED,
        ];

        // checked in the same statement, so a failure another archiver just recorded can't be missed
        if (ArchiveFailures::isAvailable()) {
            [$blockedSql, $blockedBind] = (new ArchiveFailures())->getBlockingFailureExistsCondition($invalidation);
            $sql .= " AND NOT $blockedSql";
            $bind = array_merge($bind, $blockedBind);
        }

        $statement = Db::query($sql, $bind);

        // if we updated, then we've marked the archive as started
        return $statement->rowCount() > 0;
    }

    /**
     * @deprecated since Matomo 6.1.0, use isArchiveAlreadyInProgress() instead. Will be removed in Matomo 7.
     */
    public function isSimilarArchiveInProgress($invalidation)
    {
        $table = Common::prefixTable('archive_invalidations');

        $bind = [
            $invalidation['idsite'],
            $invalidation['period'],
            $invalidation['date1'],
            $invalidation['date2'],
            $invalidation['name'],
            ArchiveInvalidator::INVALIDATION_STATUS_IN_PROGRESS,
        ];

        if (empty($invalidation['report'])) {
            $reportClause = "(report IS NULL OR report = '')";
        } else {
            $reportClause = "report = ?";
            $bind[] = $invalidation['report'];
        }

        $sql = "SELECT idinvalidation FROM `$table` WHERE idsite = ? AND `period` = ? AND date1 = ? AND date2 = ? AND `name` = ? AND `status` = ? AND ts_started IS NOT NULL AND $reportClause LIMIT 1";
        $result = Db::fetchOne($sql, $bind);

        return !empty($result);
    }

    public function getInvalidationsInProgress(
        array $idSites = [],
        array $processingHosts = [],
        ?Date $startTime = null,
        ?Date $endTime = null
    ): array {
        $table = Common::prefixTable('archive_invalidations');

        $bind = [ArchiveInvalidator::INVALIDATION_STATUS_IN_PROGRESS];
        $whereConditions = '';

        if (!empty($processingHosts)) {
            $whereConditions .= sprintf(' AND `processing_host` IN (%1$s)', Common::getSqlStringFieldsArray($processingHosts));
            $bind = array_merge($bind, $processingHosts);
        }

        if (!empty($idSites)) {
            $whereConditions .= sprintf(' AND `idsite` IN (' . implode(', ', $idSites) . ')');
        }

        if (!empty($startTime)) {
            $whereConditions .= ' AND `ts_started` > ?';
            $bind[] = $startTime->toString('Y-m-d H:i:s');
        }

        if (!empty($endTime)) {
            $whereConditions .= ' AND `ts_started` < ?';
            $bind[] = $endTime->toString('Y-m-d H:i:s');
        }

        $sql = "SELECT idinvalidation, idsite, period, date1, date2, name, report, ts_invalidated, ts_started, processing_host, process_id FROM `$table` WHERE `status` = ? $whereConditions AND ts_started IS NOT NULL ORDER BY ts_started ASC";
        return Db::fetchAll($sql, $bind);
    }

    /**
     * Gets the next invalidated archive that should be archived in a table.
     *
     * @param int $idSite
     * @param string $archivingStartTime
     * @param int[]|null $idInvalidationsToExclude
     * @param bool $useLimit Whether to limit the result set to one result or not. Used in tests only.
     * @param ArchiveFilter|null $archiveFilter If set, invalidations the filter cannot match are not returned.
     */
    public function getNextInvalidatedArchive($idSite, $archivingStartTime, $idInvalidationsToExclude = null, $useLimit = true, ?ArchiveFilter $archiveFilter = null)
    {
        $table = Common::prefixTable('archive_invalidations');
        // invalidations on hold are skipped until a failure allows a retry
        $sql = "SELECT *
                  FROM `$table`
                 WHERE idsite = ? AND status = ? AND ts_invalidated <= ?";
        $bind = [
            $idSite,
            ArchiveInvalidator::INVALIDATION_STATUS_QUEUED,
            $archivingStartTime,
        ];

        if ($archiveFilter !== null) {
            [$filterConditions, $filterBind] = $this->getArchiveFilterConditions($archiveFilter, (int) $idSite);
            foreach ($filterConditions as $condition) {
                $sql .= " AND $condition";
            }
            $bind = array_merge($bind, $filterBind);
        }

        if (!empty($idInvalidationsToExclude)) {
            $idInvalidationsToExclude = array_map('intval', $idInvalidationsToExclude);
            $sql .= " AND idinvalidation NOT IN (" . implode(',', $idInvalidationsToExclude) . ')';
        }

        // NOTE: order here is very important to ensure we process lower period archives first, and general 'all' archives before
        // segment archives, and so we use the latest idinvalidation
        $sql .= " ORDER BY date1 DESC, period ASC, CHAR_LENGTH(name) ASC, idinvalidation DESC";

        if ($useLimit) {
            $sql .= " LIMIT 1";
            return Db::fetchRow($sql, $bind);
        } else {
            return Db::fetchAll($sql, $bind);
        }
    }

    /**
     * SQL counterpart of ArchiveFilter::filterArchive(), so non-matching invalidations are never fetched.
     * Conditions may be looser than filterArchive(), but never stricter.
     *
     * @return array{0: string[], 1: string[]}
     */
    private function getArchiveFilterConditions(ArchiveFilter $archiveFilter, int $idSite): array
    {
        $conditions = [];
        $bind = [];

        $periods = $archiveFilter->getRestrictToPeriods();
        if (!empty($periods)) {
            $periodIds = array_map(fn($period) => (int) Piwik::$idPeriods[$period], $periods);
            $conditions[] = 'period IN (' . implode(',', $periodIds) . ')';
        }

        $dateRange = $archiveFilter->getRestrictToDateRange();
        if (!empty($dateRange)) {
            $conditions[] = 'date2 >= ? AND date1 <= ?';
            $bind[] = $dateRange[0]->toString();
            $bind[] = $dateRange[1]->toString();
        }

        if ($archiveFilter->isDisableSegmentsArchiving()) {
            $conditions[] = "(name = 'done' OR name LIKE 'done.%')";
        }

        $segmentHashes = $archiveFilter->getSegmentHashesToForce($idSite);
        if ($segmentHashes !== null) {
            if (empty($segmentHashes)) {
                $conditions[] = '0 = 1';
            } else {
                $nameConditions = [];
                $likeEscape = Schema::getInstance()->getLikeEscapeSql();
                foreach ($segmentHashes as $hash) {
                    $nameConditions[] = 'name = ? OR name LIKE ?' . $likeEscape;
                    $bind[] = 'done' . $hash;
                    $bind[] = 'done' . addcslashes($hash, '%_\\') . '.%';
                }
                $conditions[] = '(' . implode(' OR ', $nameConditions) . ')';
            }
        }

        $forceReport = $archiveFilter->getForceReport();
        if ($forceReport !== null && str_contains($forceReport, '.')) {
            [$plugin, $report] = explode('.', $forceReport, 2);
            $conditions[] = 'report = ? AND name LIKE ?' . Schema::getInstance()->getLikeEscapeSql();
            $bind[] = $report;
            $bind[] = 'done%.' . addcslashes($plugin, '%_\\');
        }

        return [$conditions, $bind];
    }

    /**
     * Deletes the invalidation of an archive that was processed. If another archiver put it on hold meanwhile, eg after
     * the job timed out, it is kept when the archive was invalidated again since, as that invalidation was merged into
     * it, so it is processed again.
     *
     * @param array<array-key, string|int|float|null> $invalidation
     */
    public function deleteProcessedInvalidation(array $invalidation): void
    {
        Db::query(
            'DELETE FROM `' . Common::prefixTable('archive_invalidations') . '`
              WHERE idinvalidation = ? AND (status = ? OR (status = ? AND ts_invalidated = ?))',
            [
                $invalidation['idinvalidation'], ArchiveInvalidator::INVALIDATION_STATUS_IN_PROGRESS,
                ArchiveInvalidator::INVALIDATION_STATUS_ON_HOLD, $invalidation['ts_invalidated'] ?? null,
            ]
        );
    }

    public function deleteInvalidations($archiveInvalidations)
    {
        $ids = array_column($archiveInvalidations, 'idinvalidation');
        $ids = array_map('intval', $ids);

        $table = Common::prefixTable('archive_invalidations');
        $sql = "DELETE FROM `$table` WHERE idinvalidation IN (" . implode(', ', $ids) . ")";

        Db::query($sql);
    }

    public function removeInvalidationsLike($idSite, $start)
    {
        $idSitesClause = $this->getRemoveInvalidationsIdSitesClause($idSite);

        $table = Common::prefixTable('archive_invalidations');
        $sql = "DELETE FROM `$table` WHERE $idSitesClause `name` LIKE ?" . Schema::getInstance()->getLikeEscapeSql();

        Db::query($sql, ['done%.' . str_replace('_', "\\_", $start)]);
    }

    public function removeInvalidations($idSite, $plugin, $report)
    {
        $idSitesClause = $this->getRemoveInvalidationsIdSitesClause($idSite);

        $table = Common::prefixTable('archive_invalidations');
        $sql = "DELETE FROM `$table` WHERE $idSitesClause `name` LIKE ?" . Schema::getInstance()->getLikeEscapeSql() . " AND report = ?";

        Db::query($sql, ['done%.' . str_replace('_', "\\_", $plugin), $report]);
    }

    public function isArchiveAlreadyInProgress($invalidatedArchive)
    {
        $table = Common::prefixTable('archive_invalidations');

        $bind = [
            $invalidatedArchive['idsite'],
            $invalidatedArchive['date1'],
            $invalidatedArchive['date2'],
            $invalidatedArchive['period'],
            $invalidatedArchive['name'],
        ];

        $reportClause = "(report = '' OR report IS NULL)";
        if (!empty($invalidatedArchive['report'])) {
            $reportClause = "report = ?";
            $bind[] = $invalidatedArchive['report'];
        }

        $sql = "SELECT MAX(idinvalidation) FROM `$table` WHERE idsite = ? AND date1 = ? AND date2 = ? AND `period` = ? AND `name` = ? AND status = 1 AND $reportClause";

        $inProgressInvalidation = Db::fetchOne($sql, $bind);
        return $inProgressInvalidation;
    }

    /**
     * Returns true if there is an archive that exists that can be used when aggregating an archive for $period.
     *
     * @param int $idSite
     * @return bool
     * @throws Exception
     */
    public function hasChildArchivesInPeriod($idSite, Period $period)
    {
        $date = $period->getDateStart();
        while ($date->isEarlier($period->getDateEnd()->addPeriod(1, 'month'))) {
            $archiveTable = ArchiveTableCreator::getNumericTable($date, false);
            if (empty($archiveTable)) {
                $date = $date->addPeriod(1, 'month'); // move to next archive table
                continue;
            }

            // we look for any archive that can be used to compute this one. this includes invalidated archives, since it is possible
            // under certain circumstances for them to exist, when archiving a higher period that includes them. the main example being
            // the GoogleAnalyticsImporter which disallows the recomputation of invalidated archives for imported data, since that would
            // essentially get rid of the imported data.
            $usableDoneFlags = [ArchiveWriter::DONE_OK, ArchiveWriter::DONE_INVALIDATED, ArchiveWriter::DONE_PARTIAL, ArchiveWriter::DONE_OK_TEMPORARY];

            $sql = "SELECT idarchive
                  FROM `$archiveTable`
                 WHERE idsite = ? AND date1 >= ? AND date2 <= ? AND period < ? AND `name` LIKE 'done%' AND `value` IN (" . implode(', ', $usableDoneFlags) . ")
                 LIMIT 1";
            $bind = [$idSite, $period->getDateStart()->getDatetime(), $period->getDateEnd()->getDatetime(), $period->getId()];

            $result = (bool) Db::fetchOne($sql, $bind);
            if ($result) {
                return true;
            }

            $date = $date->addPeriod(1, 'month'); // move to next archive table
        }
        return false;
    }

    /**
     * Returns true if any invalidations exists for the given
     * $idsite and $doneFlag (name column) for the $period.
     *
     * @param mixed $idSite
     * @param mixed $doneFlag
     * @param mixed $report
     * @return bool
     * @throws Exception
     */
    public function hasInvalidationForPeriodAndName($idSite, Period $period, $doneFlag, $report = null)
    {
        $table = Common::prefixTable('archive_invalidations');
        $report = (!empty($report) && !is_array($report)) ? [$report] : $report;

        if (empty($report)) {
            $sql = "SELECT idinvalidation FROM `$table` WHERE idsite = ? AND date1 = ? AND date2 = ? AND `period` = ? AND `name` = ?  AND `report` IS NULL LIMIT 1";
        } else {
            $sql = "SELECT idinvalidation FROM `$table` WHERE idsite = ? AND date1 = ? AND date2 = ? AND `period` = ? AND `name` = ? AND `report` IN (" . Common::getSqlStringFieldsArray($report) . ") LIMIT 1";
        }

        $bind = [
            $idSite,
            $period->getDateStart()->toString(),
            $period->getDateEnd()->toString(),
            $period->getId(),
            $doneFlag,
        ];

        if (!empty($report)) {
            $bind = array_merge($bind, $report);
        }

        $idInvalidation = Db::fetchOne($sql, $bind);

        if (empty($idInvalidation)) {
            return false;
        }

        return true;
    }

    public function deleteInvalidationsForSites(array $idSites)
    {
        $idSites = array_map('intval', $idSites);

        $table = Common::prefixTable('archive_invalidations');
        $sql = "DELETE FROM `$table` WHERE idsite IN (" . implode(',', $idSites) . ")";

        Db::query($sql);
    }

    public function deleteInvalidationsForDeletedSites()
    {
        $siteTable = Common::prefixTable('site');
        $table = Common::prefixTable('archive_invalidations');
        $sql = "DELETE a FROM `$table` a LEFT JOIN `$siteTable` s ON a.idsite = s.idsite WHERE s.idsite IS NULL";
        Db::query($sql);
    }

    private function getRemoveInvalidationsIdSitesClause($idSite)
    {
        if ($idSite === 'all') {
            return '';
        }

        $idSites = is_array($idSite) ? $idSite : [$idSite];
        $idSites = array_map('intval', $idSites);
        $idSitesStr = implode(',', $idSites);

        return "idsite IN ($idSitesStr) AND";
    }

    /**
     * Releases in progress invalidations for the given ids
     *
     * To avoid duplicate invalidations in the database, the method is also meant to prevent having duplicates after a reset
     * Therefor below code will check if any of the invalidations to be reset should be removed instead
     * An invalidation can be safely removed
     *  - if there exists another queued or on hold invalidation with the same parameters
     *  - if there is another running invalidation, that had been started after the current one was invalidated
     * Otherwise the invalidation will be reset
     *
     * @param array $idinvalidations
     * @throws \Zend_Db_Statement_Exception
     */
    public function releaseInProgressInvalidations(array $idinvalidations): int
    {
        $idinvalidations = array_map('intval', $idinvalidations);
        $table = Common::prefixTable('archive_invalidations');
        $changedCount = 0;

        $sql = "SELECT * FROM `$table` WHERE idinvalidation IN (" . implode(',', $idinvalidations) . ")";
        $invalidations = Db::fetchAll($sql);

        // Check invalidations one by one, to ensure we safely remove invalidations in cases where two identical ones are requested to reset
        foreach ($invalidations as $invalidation) {
            // Look for other identical invalidations that are either not started or started after the current one had been invalidated
            $query = "SELECT COUNT(*) FROM `$table` WHERE name = ? AND idsite = ? AND date1 = ? AND date2 = ? AND period = ? AND "
                   . "(status IN (?, ?) OR (status = ? AND ts_started > ?)) AND idinvalidation != ?";
            $bind = [
                $invalidation['name'],
                $invalidation['idsite'],
                $invalidation['date1'],
                $invalidation['date2'],
                $invalidation['period'],
                ArchiveInvalidator::INVALIDATION_STATUS_QUEUED,
                ArchiveInvalidator::INVALIDATION_STATUS_ON_HOLD,
                ArchiveInvalidator::INVALIDATION_STATUS_IN_PROGRESS,
                $invalidation['ts_invalidated'],
                $invalidation['idinvalidation'],
            ];

            if (empty($invalidation['report'])) {
                $query .= " AND (report IS NULL OR report = '')";
            } else {
                $query .= " AND report = ?";
                $bind[] = $invalidation['report'];
            }

            $count = Db::fetchOne($query, $bind);

            if ($count > 0) {
                $this->logger->info(
                    'Found duplicate invalidation for params (name = {name}, idsite = {idsite}, date1 = {date1}, date2 = {date2}, period = {period}, report = {report}). Removing invalidation {idinvalidation} instead of resetting it.',
                    $invalidation
                );

                $sql = "DELETE FROM `$table` WHERE status = ? AND idinvalidation = ?";

                $bind = [
                    ArchiveInvalidator::INVALIDATION_STATUS_IN_PROGRESS,
                    $invalidation['idinvalidation'],
                ];

                $query = Db::query($sql, $bind);
                $changedCount += $query->rowCount();
            } else {
                $sql = "UPDATE `$table` SET status = ?, processing_host = NULL, process_id = NULL, ts_started = NULL WHERE status = ? AND idinvalidation = ?";

                $bind = [
                    ArchiveInvalidator::INVALIDATION_STATUS_QUEUED,
                    ArchiveInvalidator::INVALIDATION_STATUS_IN_PROGRESS,
                    $invalidation['idinvalidation'],
                ];

                $query = Db::query($sql, $bind);
                $changedCount += $query->rowCount();
            }
        }

        return $changedCount;
    }

    /**
     * Puts an invalidation whose archiving failed on hold, or deletes it if the same archive is already queued, on
     * hold, or started after it was invalidated, so at most one invalidation per archive waits.
     *
     * @param array<array-key, string|int|float|null> $invalidation
     * @return bool false if it was no longer in progress
     */
    public function holdFailedInvalidation(array $invalidation): bool
    {
        $table = Common::prefixTable('archive_invalidations');

        $idTwin = Db::fetchOne(
            "SELECT idinvalidation FROM `$table` WHERE idsite = ? AND date1 = ? AND period = ? AND date2 = ? AND name = ?
                AND IFNULL(`report`, '') = ? AND (status IN (?, ?) OR (status = ? AND ts_started > ?)) AND idinvalidation != ? LIMIT 1",
            [
                $invalidation['idsite'], $invalidation['date1'], $invalidation['period'], $invalidation['date2'], $invalidation['name'],
                (string) ($invalidation['report'] ?? ''), ArchiveInvalidator::INVALIDATION_STATUS_QUEUED,
                ArchiveInvalidator::INVALIDATION_STATUS_ON_HOLD, ArchiveInvalidator::INVALIDATION_STATUS_IN_PROGRESS,
                $invalidation['ts_invalidated'] ?? null, $invalidation['idinvalidation'],
            ]
        );

        if (false !== $idTwin) {
            return Db::query(
                "DELETE FROM `$table` WHERE idinvalidation = ? AND status = ?",
                [$invalidation['idinvalidation'], ArchiveInvalidator::INVALIDATION_STATUS_IN_PROGRESS]
            )->rowCount() > 0;
        }

        return Db::query(
            "UPDATE `$table` SET status = ?, ts_started = NULL, processing_host = NULL, process_id = NULL WHERE idinvalidation = ? AND status = ?",
            [ArchiveInvalidator::INVALIDATION_STATUS_ON_HOLD, $invalidation['idinvalidation'], ArchiveInvalidator::INVALIDATION_STATUS_IN_PROGRESS]
        )->rowCount() > 0;
    }

    /**
     * @return int number of reset invalidations
     */
    public function resetFailedArchivingJobs()
    {
        $idsToReset = array_column($this->getTimedOutArchivingJobs(), 'idinvalidation');

        if (empty($idsToReset)) {
            return 0;
        }

        return $this->releaseInProgressInvalidations($idsToReset);
    }

    /**
     * Invalidations in progress for longer than [General] archive_failure_recovery_timeout, eg because the job hangs
     * or the archiver running it died.
     *
     * @return list<array<array-key, string|int|float|null>> including the timeout applied, as 'recovery_timeout'
     */
    public function getTimedOutArchivingJobs(): array
    {
        $timedOutJobs = [];

        foreach ($this->getInvalidationsInProgress() as $invalidation) {
            $archiveFailureRecoveryTimeout = GeneralConfig::getIntegerConfigValue('archive_failure_recovery_timeout', 86400, (int) $invalidation['idsite']);

            if (empty($invalidation['ts_started']) || Date::factory($invalidation['ts_started'])->getTimestamp() < Date::now()->getTimestamp() - $archiveFailureRecoveryTimeout) {
                $invalidation['recovery_timeout'] = $archiveFailureRecoveryTimeout;
                $timedOutJobs[] = $invalidation;
            }
        }

        return $timedOutJobs;
    }

    public function getRecordsContainedInArchives(Date $archiveStartDate, array $idArchives, $requestedRecords): array
    {
        $idArchives = array_map('intval', $idArchives);
        $idArchives = implode(',', $idArchives);

        $requestedRecords = is_string($requestedRecords) ? [$requestedRecords] : $requestedRecords;
        $placeholders = Common::getSqlStringFieldsArray($requestedRecords);

        $countSql = "SELECT DISTINCT name FROM `%s` WHERE idarchive IN ($idArchives) AND name IN ($placeholders) LIMIT " . count($requestedRecords);

        $numericTable = ArchiveTableCreator::getNumericTable($archiveStartDate, false);
        $blobTable = ArchiveTableCreator::getBlobTable($archiveStartDate, false);

        // if the requested metrics look numeric, prioritize the numeric table, otherwise the blob table. this way, if all the metrics are
        // found in this table (which will be most of the time), we don't have to query the other table
        if ($this->doRequestedRecordsLookNumeric($requestedRecords)) {
            $tablesToSearch = [$numericTable, $blobTable];
        } else {
            $tablesToSearch = [$blobTable, $numericTable];
        }

        $existingRecords = [];
        foreach ($tablesToSearch as $tableName) {
            if (empty($tableName)) {
                continue;
            }

            $sql = sprintf($countSql, $tableName);
            $rows = Db::fetchAll($sql, $requestedRecords);
            $existingRecords = array_merge($existingRecords, array_column($rows, 'name'));

            if (count($existingRecords) == count($requestedRecords)) {
                break;
            }
        }
        return $existingRecords;
    }

    private function isCutOffGroupConcatResult($pair)
    {
        $position = strpos($pair, '.');
        return $position === false || $position === strlen($pair) - 1;
    }

    private function getHashFromDoneFlag($doneFlag)
    {
        preg_match('/^done([a-zA-Z0-9]+)/', $doneFlag, $matches);
        return $matches[1] ?? '';
    }

    private function doRequestedRecordsLookNumeric(array $requestedRecords): bool
    {
        foreach ($requestedRecords as $record) {
            if (preg_match('/^nb_/', $record)) {
                return true;
            }
        }
        return false;
    }
}
