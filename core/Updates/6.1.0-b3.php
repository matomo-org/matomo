<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Updates;

use Piwik\Archive\ArchiveInvalidator;
use Piwik\Cache;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\CronArchive\ReArchiveList;
use Piwik\CronArchive\SegmentArchiving;
use Piwik\Date;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Segment;
use Piwik\Segment\SegmentExpression;
use Piwik\SettingsPiwik;
use Piwik\Updater;
use Piwik\Updater\Migration;
use Piwik\Updater\Migration\Custom as CustomMigration;
use Piwik\Updates;

class Updates_6_1_0_b3 extends Updates
{
    /**
     * A Continent segment now applies its operator to the continent of the visit country, where it used to
     * match the countries of the continent it names whatever the operator, so `!=` matched the very continent
     * it excludes. It also puts a visit without a country or with the legacy Tibet code on the continent the
     * Continent report shows, and ignores the case of the stored code whatever the collation, so any Continent
     * condition may now select other visits.
     * Its saved segments, and those `core:archive` gets from the config or a plugin, keep their definition, so the
     * reports archived for them since the start of the current month are rearchived, or only invalidated for the
     * segments `core:archive` does not archive.
     *
     * @return Migration[]
     */
    public function getMigrations(Updater $updater)
    {
        $table = Common::prefixTable('segment');
        if (!DbHelper::tableExists($table)) {
            return [];
        }

        if (empty(Piwik::getEarliestDateToRearchive())) {
            return [];
        }

        $startOfMonth = Date::factory(Date::now()->toString('Y-m') . '-01');

        $segments = Db::fetchAll(
            sprintf('SELECT idsegment, definition, enable_only_idsite, auto_archive, ts_created, ts_last_edit FROM `%s` WHERE deleted = 0 AND definition LIKE ? ORDER BY idsegment', $table),
            ['%continentCode%']
        );

        /** @var SegmentArchiving $segmentArchiving */
        $segmentArchiving = StaticContainer::get(SegmentArchiving::class);

        $allIdSites = $this->getAllIdSites();
        $segmentsToRearchive = [];
        foreach ($segments as $segment) {
            $idSegment = (int) $segment['idsegment'];
            $definition = $segment['definition'];

            // like Segment, a definition may have been stored encoded, separators included
            $parsedDefinitions = array_filter([$this->parseConditions($definition), $this->parseConditions(urldecode($definition))], 'is_array');
            if (empty($parsedDefinitions)) {
                StaticContainer::get(LoggerInterface::class)->notice(
                    'Segment {segment} could not be parsed, its reports are not rearchived',
                    ['segment' => $idSegment]
                );
                continue;
            }

            if (!in_array(true, array_map([$this, 'hasAContinentCondition'], $parsedDefinitions), true)) {
                continue;
            }

            $idSites = empty($segment['enable_only_idsite']) ? 'all' : [(int) $segment['enable_only_idsite']];
            // a segment of a site deleted before segments were deleted with their site
            if (is_array($idSites) && !in_array($idSites[0], $allIdSites, true)) {
                StaticContainer::get(LoggerInterface::class)->notice(
                    'Segment {segment} is on a site that no longer exists, its reports are not rearchived',
                    ['segment' => $idSegment]
                );
                continue;
            }

            $startDate = $this->getStartDate($segmentArchiving, $segment, $startOfMonth);
            $isAutoArchived = $segmentArchiving->isAutoArchivingEnabledFor($segment);

            // the same definition saved by several users, encoded or not, shares its archives, so it is rearchived once,
            // from the earliest start date of its copies
            $key = urldecode($definition) . '|' . json_encode($idSites);
            if (isset($segmentsToRearchive[$key])) {
                $segmentToRearchive = &$segmentsToRearchive[$key];
                $segmentToRearchive['startDate'] = $startDate->isEarlier($segmentToRearchive['startDate']) ? $startDate : $segmentToRearchive['startDate'];
                $segmentToRearchive['isAutoArchived'] = $segmentToRearchive['isAutoArchived'] || $isAutoArchived;
                unset($segmentToRearchive);
                continue;
            }

            $segmentsToRearchive[$key] = [
                'segment' => (string) $idSegment,
                'definition' => $definition,
                'idSites' => $idSites,
                'startDate' => $startDate,
                'isAutoArchived' => $isAutoArchived,
            ];
        }

        // the segments core:archive also archives for every site, set in the config or by a plugin
        foreach (SettingsPiwik::getKnownSegmentsToArchive() as $definition) {
            $key = urldecode($definition) . '|' . json_encode('all');
            if (isset($segmentsToRearchive[$key]) || !$this->hasAContinentConditionIn($definition)) {
                continue;
            }

            $segmentsToRearchive[$key] = [
                'segment' => $definition,
                'definition' => $definition,
                'idSites' => 'all',
                'startDate' => $startOfMonth,
                'isAutoArchived' => true,
            ];
        }

        // reports are rearchived up to yesterday, as today's are archived again anyway
        $segmentsToRearchive = array_filter($segmentsToRearchive, function (array $segmentToRearchive) {
            return $segmentToRearchive['startDate']->isEarlier(Date::today());
        });

        $segmentsOfSitesByKey = $this->getSegmentsOfSites($segmentsToRearchive);

        $migrations = [];
        foreach ($segmentsToRearchive as $key => $segmentToRearchive) {
            ['segment' => $segmentLabel, 'startDate' => $startDate] = $segmentToRearchive;

            $segmentsOfSites = $segmentsOfSitesByKey[$key];
            if (empty($segmentsOfSites)) {
                StaticContainer::get(LoggerInterface::class)->notice(
                    'Segment {segment} is no longer valid on any of its sites, its reports are not rearchived',
                    ['segment' => $segmentLabel]
                );
                continue;
            }

            $migrationHint = $this->getMigrationHint($segmentLabel, $segmentsOfSites, $startDate);

            if (!$segmentToRearchive['isAutoArchived']) {
                // core:archive never archives this segment and would only drop its invalidations,
                // so its archives are marked as invalidated, to be archived again when viewed
                $migrations[] = new CustomMigration(function () use ($segmentLabel, $segmentsOfSites, $startDate) {
                    $this->invalidateArchives($segmentLabel, $segmentsOfSites, $startDate);
                }, $migrationHint);
                continue;
            }

            $migrations[] = new CustomMigration(function () use ($segmentLabel, $segmentsOfSites, $startDate) {
                $this->scheduleReArchiving($segmentLabel, $segmentsOfSites, $startDate);
            }, $migrationHint);
        }

        return $migrations;
    }

    /**
     * One command per site when the segment is only valid site by site, as a command for all of them would fail.
     *
     * @param string $segmentLabel the ID of a saved segment, or the definition of one set in the config or by a plugin
     * @param array<array{0: 'all'|int[], 1: Segment}> $segmentsToRearchive
     */
    private function getMigrationHint(string $segmentLabel, array $segmentsToRearchive, Date $startDate): string
    {
        $commands = [];
        foreach ($segmentsToRearchive as [$sites]) {
            $commands[] = sprintf(
                './console core:invalidate-report-data --sites=%s --dates=%s,today --segment=%s',
                is_array($sites) ? implode(',', $sites) : $sites,
                $startDate->toString(),
                ctype_digit($segmentLabel) ? $segmentLabel : escapeshellarg($segmentLabel)
            );
        }

        return implode("\n", $commands);
    }

    /**
     * The segment is rearchived from where it would be when its definition is edited, see
     * process_new_segments_from, but not before the start of the current month.
     */
    private function getStartDate(SegmentArchiving $segmentArchiving, array $segment, Date $startOfMonth): Date
    {
        $startDate = $segmentArchiving->getReArchiveSegmentStartDate($segment);
        if (empty($startDate) || $startDate->isEarlier($startOfMonth)) {
            return $startOfMonth;
        }

        return Date::factory($startDate->toString());
    }

    /**
     * @param array<array{0: 'all'|int[], 1: Segment}> $segmentsToRearchive
     */
    private function scheduleReArchiving(string $segmentLabel, array $segmentsToRearchive, Date $startDate): void
    {
        // the entries ArchiveInvalidator::scheduleReArchiving() adds, added at once as the list is rewritten on each addition
        $items = [];
        foreach ($segmentsToRearchive as [$sites, $segment]) {
            $items[] = json_encode([
                'idSites' => $sites,
                'pluginName' => null,
                'report' => null,
                'startDate' => $startDate->getTimestamp(),
                'segment' => $segment->getOriginalString(),
            ]);
        }

        try {
            (new ReArchiveList())->add($items);
        } catch (\Throwable $e) {
            StaticContainer::get(LoggerInterface::class)->warning(
                'The reports of segment {segment} could not be scheduled for rearchiving: {exception}',
                ['segment' => $segmentLabel, 'exception' => $e->getMessage()]
            );
        }
    }

    /**
     * @param array<array{0: 'all'|int[], 1: Segment}> $segmentsToRearchive
     */
    private function invalidateArchives(string $segmentLabel, array $segmentsToRearchive, Date $startDate): void
    {
        $dates = [];
        for ($date = $startDate; $date->isEarlier(Date::today()); $date = $date->addDay(1)) {
            $dates[] = $date;
        }

        $invalidator = StaticContainer::get(ArchiveInvalidator::class);
        foreach ($segmentsToRearchive as [$sites, $segment]) {
            try {
                $invalidator->markArchivesAsInvalidated(
                    is_array($sites) ? $sites : $this->getAllIdSites(),
                    $dates,
                    'day',
                    $segment,
                    $cascadeDown = false,
                    $forceInvalidateNonexistentRanges = false,
                    $name = null,
                    $ignorePurgeLogDataDate = false,
                    $doNotCreateInvalidations = true
                );
            } catch (\Throwable $e) {
                StaticContainer::get(LoggerInterface::class)->warning(
                    'The reports of segment {segment} could not be invalidated: {exception}',
                    ['segment' => $segmentLabel, 'exception' => $e->getMessage()]
                );
            }
        }
    }

    /**
     * A segment of every site may only be valid in the context of a site, eg. one on a custom
     * dimension, so it is then rearchived site by site.
     *
     * @param array<string, array{definition: string, idSites: 'all'|int[]}> $segmentsToRearchive
     * @return array<string, array<array{0: 'all'|int[], 1: Segment}>> by the keys of $segmentsToRearchive,
     *                                                                 empty for a segment valid on none of its sites
     */
    private function getSegmentsOfSites(array $segmentsToRearchive): array
    {
        $segmentsOfSites = [];
        $definitionsToCheckSiteBySite = [];
        // the segments of every site first, as they share the segments metadata of all sites
        uasort($segmentsToRearchive, function (array $a, array $b) {
            return (int) is_array($a['idSites']) <=> (int) is_array($b['idSites']);
        });
        foreach ($segmentsToRearchive as $key => ['definition' => $definition, 'idSites' => $idSites]) {
            $segment = $this->createSegment($definition, is_array($idSites) ? $idSites : []);
            $segmentsOfSites[$key] = $segment ? [[$idSites, $segment]] : [];

            if (is_array($idSites)) {
                $this->flushSegmentsMetadata();
            } elseif (!$segment) {
                $definitionsToCheckSiteBySite[$key] = $definition;
            }
        }

        if (!empty($definitionsToCheckSiteBySite)) {
            // site by site, so the segments metadata of each site is built once for all these segments
            foreach ($this->getAllIdSites() as $idSite) {
                foreach ($definitionsToCheckSiteBySite as $key => $definition) {
                    $segment = $this->createSegment($definition, [$idSite]);
                    if ($segment) {
                        $segmentsOfSites[$key][] = [[$idSite], $segment];
                    }
                }
                $this->flushSegmentsMetadata();
            }
        }

        return $segmentsOfSites;
    }

    /**
     * The segments metadata cached for each site would otherwise add up until the update ends.
     */
    private function flushSegmentsMetadata(): void
    {
        Cache::getTransientCache()->flushAll();
    }

    /**
     * @return int[]
     */
    private function getAllIdSites(): array
    {
        return array_map('intval', array_column(Db::fetchAll(sprintf('SELECT idsite FROM `%s`', Common::prefixTable('site'))), 'idsite'));
    }

    /**
     * @return array|null the conditions as returned by {@see SegmentExpression::parseSubExpressions()}, null if the definition cannot be parsed
     */
    private function parseConditions(string $definition): ?array
    {
        try {
            return (new SegmentExpression($definition))->parseSubExpressions();
        } catch (\Exception $e) {
            return null;
        }
    }

    private function hasAContinentConditionIn(string $definition): bool
    {
        $parsedDefinitions = array_filter([$this->parseConditions($definition), $this->parseConditions(urldecode($definition))], 'is_array');

        return in_array(true, array_map([$this, 'hasAContinentCondition'], $parsedDefinitions), true);
    }

    private function hasAContinentCondition(array $conditions): bool
    {
        foreach ($conditions as $orConditions) {
            foreach ($orConditions as $condition) {
                if ($condition[SegmentExpression::INDEX_OPERAND_NAME] === 'continentCode') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param int[] $idSites
     */
    private function createSegment(string $definition, array $idSites): ?Segment
    {
        try {
            return new Segment($definition, $idSites);
        } catch (\Exception $e) {
            return null;
        }
    }

    public function doUpdate(Updater $updater)
    {
        $updater->executeMigrations(__FILE__, $this->getMigrations($updater));
    }
}
