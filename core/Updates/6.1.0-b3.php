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
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\CronArchive\ReArchiveList;
use Piwik\CronArchive\SegmentArchiving;
use Piwik\Date;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Segment;
use Piwik\Segment\SegmentExpression;
use Piwik\Updater;
use Piwik\Updater\Migration;
use Piwik\Updater\Migration\Custom as CustomMigration;
use Piwik\Updates;

class Updates_6_1_0_b3 extends Updates
{
    /**
     * @var int[]|null
     */
    private $allIdSites = null;

    /**
     * A Continent segment now applies its operator to the continent of the visit country, where it used to
     * match the countries of the continent it names whatever the operator, so `!=` matched the very continent
     * it excludes. It also puts a visit without a country or with the legacy Tibet code on the continent the
     * Continent report shows, and ignores the case of the stored code whatever the collation, so any Continent
     * condition may now select other visits.
     * Its saved segments, and those `core:archive` gets from the config or a plugin, keep their
     * definition, so the reports archived for them since the start of the current month are rearchived, or only
     * invalidated for the segments `core:archive` does not archive.
     *
     * @return Migration[]
     */
    public function getMigrations(Updater $updater)
    {
        $table = Common::prefixTable('segment');
        if (!DbHelper::tableExists($table)) {
            return [];
        }

        // the commands are still listed, for admins who rearchive by hand
        $isRearchivingEnabled = !empty(Piwik::getEarliestDateToRearchive());

        $startOfMonth = Date::today()->setDay(1);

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

            $parsedDefinitions = $this->parseDefinition($definition);
            if (empty($parsedDefinitions)) {
                StaticContainer::get(LoggerInterface::class)->notice(
                    'Segment {segment} could not be parsed, its reports are not rearchived',
                    ['segment' => $idSegment]
                );
                continue;
            }

            if (!$this->hasAContinentCondition($parsedDefinitions)) {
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

            $this->addSegmentToRearchive($segmentsToRearchive, (string) $idSegment, $definition, $idSites, $startDate, $isAutoArchived);
        }

        foreach ($this->getSegmentsOfConfigAndPlugins() as $definition) {
            if ($this->hasAContinentCondition($this->parseDefinition($definition))) {
                $this->addSegmentToRearchive($segmentsToRearchive, $definition, $definition, 'all', $startOfMonth, true);
            }
        }

        // the segments core:archive also archives for a single site, added by a plugin
        $plugins = $this->getPluginsButSegmentEditor();
        if (!empty($plugins)) {
            $failures = [];
            $replacedIdSites = [];
            foreach ($allIdSites as $idSite) {
                [$definitions, $exception] = $this->addSegmentsOfPlugins('Segments.getKnownSegmentsToArchiveForSite', [], $plugins, $idSite);
                if (!is_array($definitions)) {
                    $replacedIdSites[] = $idSite;
                    continue;
                }
                if ($exception !== null) {
                    // by where it was thrown, as the message often names the site
                    $thrownAt = $this->getThrownAt($exception);
                    $failures[$thrownAt]['exception'] = $failures[$thrownAt]['exception'] ?? $exception->getMessage();
                    $failures[$thrownAt]['idSites'][] = $idSite;
                }

                foreach ($this->filterSegments($definitions) as $definition) {
                    if ($this->hasAContinentCondition($this->parseDefinition($definition))) {
                        $this->addSegmentToRearchive($segmentsToRearchive, $definition, $definition, [$idSite], $startOfMonth, true);
                    }
                }
            }

            // logged once per place a plugin throws, as a failing plugin usually fails for every site
            foreach ($failures as $thrownAt => ['exception' => $message, 'idSites' => $idSites]) {
                StaticContainer::get(LoggerInterface::class)->warning(
                    'The segments to archive for sites {idSites} could not all be read from the plugins, those read are still rearchived: {thrownAt}, eg. {exception}',
                    ['idSites' => implode(',', $idSites), 'thrownAt' => $thrownAt, 'exception' => $message]
                );
            }
            if (!empty($replacedIdSites)) {
                StaticContainer::get(LoggerInterface::class)->warning(
                    'A plugin replaced the segments to archive for sites {idSites}, the segments plugins add for a single site are not rearchived for these sites, and core:archive may fail until that plugin is fixed',
                    ['idSites' => implode(',', $replacedIdSites)]
                );
            }
        }

        // a segment saved for one site is already rearchived as a segment of every site, from the same date or earlier
        foreach ($segmentsToRearchive as $key => $segmentToRearchive) {
            if (!is_array($segmentToRearchive['idSites'])) {
                continue;
            }

            $ofEverySite = $segmentsToRearchive[urldecode($segmentToRearchive['definition']) . '|' . json_encode('all')] ?? null;
            if (
                $ofEverySite
                && !$segmentToRearchive['startDate']->isEarlier($ofEverySite['startDate'])
                && ($ofEverySite['isAutoArchived'] || !$segmentToRearchive['isAutoArchived'])
            ) {
                unset($segmentsToRearchive[$key]);
            }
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
                $migrations[] = new CustomMigration(function () use ($isRearchivingEnabled, $segmentLabel, $segmentsOfSites, $startDate) {
                    if ($isRearchivingEnabled) {
                        $this->invalidateArchives($segmentLabel, $segmentsOfSites, $startDate);
                    }
                }, $migrationHint);
                continue;
            }

            $migrations[] = new CustomMigration(function () use ($isRearchivingEnabled, $segmentLabel, $segmentsOfSites, $startDate) {
                if ($isRearchivingEnabled) {
                    $this->scheduleReArchiving($segmentLabel, $segmentsOfSites, $startDate);
                }
            }, $migrationHint);
        }

        return $migrations;
    }

    /**
     * The segments core:archive archives for every site, set in the config or added by a plugin, as
     * {@see \Piwik\SettingsPiwik::getKnownSegmentsToArchive()} lists them, except those SegmentEditor adds from the saved
     * segments, so a saved segment keeps the start date of its backfill. A single segment set in the config without
     * `[]` is read too, although core:archive fails on it.
     *
     * @return string[]
     */
    private function getSegmentsOfConfigAndPlugins(): array
    {
        $configDefinitions = (array) (Config::getInstance()->Segments['Segments'] ?? []);

        $plugins = $this->getPluginsButSegmentEditor();
        if (empty($plugins)) {
            return $this->filterSegments($configDefinitions);
        }

        [$definitions, $exception] = $this->addSegmentsOfPlugins('Segments.getKnownSegmentsToArchiveAllSites', $configDefinitions, $plugins);
        if (!is_array($definitions)) {
            StaticContainer::get(LoggerInterface::class)->warning(
                'A plugin replaced the segments to archive for every site, only those of the config are rearchived, and core:archive may fail until that plugin is fixed'
            );

            return $this->filterSegments($configDefinitions);
        }

        if ($exception !== null) {
            // eg. a plugin whose own update is still pending
            StaticContainer::get(LoggerInterface::class)->warning(
                'The segments to archive for every site could not all be read from the plugins, those read are still rearchived: {thrownAt}, {exception}',
                ['thrownAt' => $this->getThrownAt($exception), 'exception' => $exception->getMessage()]
            );
        }

        return $this->filterSegments($definitions);
    }

    /**
     * SegmentEditor adds the saved segments, which the update reads with their backfill start date.
     *
     * @return \Piwik\Plugin[] an empty list when no other plugin is activated, as an empty list would post an event to every plugin
     */
    private function getPluginsButSegmentEditor(): array
    {
        $plugins = PluginManager::getInstance()->getPluginsLoadedAndActivated();
        unset($plugins['SegmentEditor']);

        return array_values($plugins);
    }

    /**
     * @param string[] $definitions
     * @param \Piwik\Plugin[] $plugins
     * @return array{0: mixed, 1: \Throwable|null} the definitions as the listeners leave them, as they get them by reference,
     *                                             and the exception a listener threw, if any
     */
    private function addSegmentsOfPlugins(string $eventName, array $definitions, array $plugins, ?int $idSite = null): array
    {
        $params = $idSite === null ? [&$definitions] : [&$definitions, $idSite];
        try {
            Piwik::postEvent($eventName, $params, $pending = false, $plugins);
        } catch (\Throwable $e) {
            return [$definitions, $e];
        }

        return [$definitions, null];
    }

    private function getThrownAt(\Throwable $exception): string
    {
        return $this->getThrownAtFromFrames(
            get_class($exception),
            array_merge([['file' => $exception->getFile(), 'line' => $exception->getLine()]], $exception->getTrace())
        );
    }

    /**
     * Where the exception was thrown, and the listener it went through, ie. the outermost frame in a Matomo plugin
     * before the update posted the event, so the failures of two plugins, eg. both refused by the database, are told apart.
     *
     * @param array<array{file?: string, line?: int}> $frames from where it was thrown outwards
     */
    private function getThrownAtFromFrames(string $class, array $frames): string
    {
        $pluginsDir = realpath(PIWIK_INCLUDE_PATH) . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR;
        $thrownAt = ($frames[0]['file'] ?? '') . ':' . ($frames[0]['line'] ?? 0);
        $where = $thrownAt;
        foreach ($frames as $frame) {
            $file = $frame['file'] ?? '';
            // the update posted the event here, the outer frames are its callers, eg. CoreUpdater
            if ($file === __FILE__) {
                break;
            }
            if (str_starts_with($file, $pluginsDir)) {
                $where = $file . ':' . ($frame['line'] ?? 0);
            }
        }

        return $class . ' in ' . $where . ($where === $thrownAt ? '' : ', thrown at ' . $thrownAt);
    }

    /**
     * @return string[] the definitions, without those a plugin added that are not strings, as the event does not check them
     */
    private function filterSegments(array $definitions): array
    {
        return array_unique(array_filter($definitions, 'is_string'));
    }

    /**
     * The same definition, saved by several users, encoded or not, or also set in the config, shares its archives,
     * so it is rearchived once, from the earliest start date of its copies.
     *
     * @param 'all'|int[] $idSites
     */
    private function addSegmentToRearchive(
        array &$segmentsToRearchive,
        string $segmentLabel,
        string $definition,
        $idSites,
        Date $startDate,
        bool $isAutoArchived
    ): void {
        $key = urldecode($definition) . '|' . json_encode($idSites);
        if (isset($segmentsToRearchive[$key])) {
            $segmentToRearchive = &$segmentsToRearchive[$key];
            $segmentToRearchive['startDate'] = $startDate->isEarlier($segmentToRearchive['startDate']) ? $startDate : $segmentToRearchive['startDate'];
            $segmentToRearchive['isAutoArchived'] = $segmentToRearchive['isAutoArchived'] || $isAutoArchived;
            return;
        }

        $segmentsToRearchive[$key] = [
            'segment' => $segmentLabel,
            'definition' => $definition,
            'idSites' => $idSites,
            'startDate' => $startDate,
            'isAutoArchived' => $isAutoArchived,
        ];
    }

    /**
     * One command per site when the segment is only valid site by site, as a command for all of them would fail.
     *
     * @param string $segmentLabel the ID of a saved segment, or the definition of one set in the config or by a plugin
     * @param array<array{0: 'all'|int[], 1: Segment}> $segmentsOfSites
     */
    private function getMigrationHint(string $segmentLabel, array $segmentsOfSites, Date $startDate): string
    {
        $commands = [];
        foreach ($segmentsOfSites as [$sites]) {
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
     * @param array<array{0: 'all'|int[], 1: Segment}> $segmentsOfSites
     */
    private function scheduleReArchiving(string $segmentLabel, array $segmentsOfSites, Date $startDate): void
    {
        // the entries ArchiveInvalidator::scheduleReArchiving() adds, added at once as the list is rewritten on each addition
        $items = [];
        foreach ($segmentsOfSites as [$sites, $segment]) {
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
     * @param array<array{0: 'all'|int[], 1: Segment}> $segmentsOfSites
     */
    private function invalidateArchives(string $segmentLabel, array $segmentsOfSites, Date $startDate): void
    {
        $dates = [];
        for ($date = $startDate; $date->isEarlier(Date::today()); $date = $date->addDay(1)) {
            $dates[] = $date;
        }

        $invalidator = StaticContainer::get(ArchiveInvalidator::class);
        foreach ($segmentsOfSites as [$sites, $segment]) {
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
        $definitionsOfEverySite = [];
        $definitionsBySite = [];
        foreach ($segmentsToRearchive as $key => ['definition' => $definition, 'idSites' => $idSites]) {
            $segmentsOfSites[$key] = [];
            if (is_array($idSites)) {
                $definitionsBySite[$idSites[0]][$key] = $definition;
                continue;
            }

            $segment = $this->createSegment($definition, []);
            if ($segment) {
                $segmentsOfSites[$key][] = [$idSites, $segment];
            } else {
                $definitionsOfEverySite[$key] = $definition;
            }
        }
        $this->flushSegmentsMetadata();

        // site by site, so the segments metadata of each site is built once for all its segments
        foreach ($this->getAllIdSites() as $idSite) {
            $definitions = $definitionsOfEverySite + ($definitionsBySite[$idSite] ?? []);
            if (empty($definitions)) {
                continue;
            }

            foreach ($definitions as $key => $definition) {
                $segment = $this->createSegment($definition, [$idSite]);
                if ($segment) {
                    $segmentsOfSites[$key][] = [[$idSite], $segment];
                }
            }
            $this->flushSegmentsMetadata();
        }

        return $segmentsOfSites;
    }

    /**
     * The segments metadata cached for each site would otherwise add up until the update ends. It is spread over
     * several cache entries, eg. of the segments list and of the dimensions, so the whole transient cache is flushed.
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
        if ($this->allIdSites === null) {
            $this->allIdSites = array_map('intval', array_column(Db::fetchAll(sprintf('SELECT idsite FROM `%s` ORDER BY idsite', Common::prefixTable('site'))), 'idsite'));
        }

        return $this->allIdSites;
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

    /**
     * Like Segment, a definition may have been stored encoded, separators included, so it is parsed as is and decoded.
     *
     * @return array[] the conditions of each parsable form, empty if none can be parsed
     */
    private function parseDefinition(string $definition): array
    {
        return array_filter([$this->parseConditions($definition), $this->parseConditions(urldecode($definition))], 'is_array');
    }

    /**
     * @param array[] $parsedDefinitions
     */
    private function hasAContinentCondition(array $parsedDefinitions): bool
    {
        foreach ($parsedDefinitions as $conditions) {
            foreach ($conditions as $orConditions) {
                foreach ($orConditions as $condition) {
                    if ($condition[SegmentExpression::INDEX_OPERAND_NAME] === 'continentCode') {
                        return true;
                    }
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
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function doUpdate(Updater $updater)
    {
        $updater->executeMigrations(__FILE__, $this->getMigrations($updater));
    }
}
