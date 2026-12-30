<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Updates;

use Piwik\Archive\ArchiveInvalidator;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\CronArchive\SegmentArchiving;
use Piwik\Date;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Segment;
use Piwik\Segment\SegmentExpression;
use Piwik\Updater;
use Piwik\Updater\Migration;
use Piwik\Updater\Migration\Custom as CustomMigration;
use Piwik\Updates;

class Updates_6_2_0_b1 extends Updates
{
    /**
     * A Continent segment now applies its operator to the continent of the visit country, where it used to
     * match the countries of the continent it names whatever the operator, so `!=` matched the very continent
     * it excludes. It also puts a visit without a country or with the legacy Tibet code on the continent the
     * Continent report shows, and ignores the case of the stored code whatever the collation, so any Continent
     * condition may now select other visits.
     * The saved segments keep their definition, so the reports archived for them since the start of the current
     * month are rearchived.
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
            sprintf('SELECT idsegment, definition, enable_only_idsite, ts_created, ts_last_edit FROM `%s` WHERE deleted = 0 AND definition LIKE ? ORDER BY idsegment', $table),
            ['%continentCode%']
        );

        $allIdSites = array_map('intval', array_column(Db::fetchAll(sprintf('SELECT idsite FROM `%s`', Common::prefixTable('site'))), 'idsite'));

        /** @var SegmentArchiving $segmentArchiving */
        $segmentArchiving = StaticContainer::get(SegmentArchiving::class);
        $logger = StaticContainer::get(LoggerInterface::class);

        $migrations = [];
        foreach ($segments as $savedSegment) {
            $idSegment = (int) $savedSegment['idsegment'];
            $definition = $savedSegment['definition'];

            if (!$this->hasAContinentCondition($definition)) {
                continue;
            }

            $idSites = empty($savedSegment['enable_only_idsite']) ? 'all' : [(int) $savedSegment['enable_only_idsite']];
            // a segment of a site deleted before segments were deleted with their site
            if (is_array($idSites) && !in_array($idSites[0], $allIdSites, true)) {
                $logger->notice('Segment {segment} is on a site that no longer exists, its reports are not rearchived', ['segment' => $idSegment]);
                continue;
            }

            // reports are rearchived up to yesterday, as today's are archived again anyway
            $startDate = $this->getStartDate($segmentArchiving, $savedSegment, $startOfMonth);
            if (!$startDate->isEarlier(Date::today())) {
                continue;
            }

            try {
                $segment = new Segment($definition, is_array($idSites) ? $idSites : []);
            } catch (\Throwable $e) {
                // eg. a segment of every site on a custom dimension, which is only a segment in the context of a site
                $logger->notice(
                    'Segment {segment} is not valid for its sites, its reports are not rearchived. Run core:invalidate-report-data with --segment={segment} for each site it applies to: {exception}',
                    ['segment' => $idSegment, 'exception' => $e->getMessage()]
                );
                continue;
            }

            $migrations[] = new CustomMigration(function () use ($isRearchivingEnabled, $idSites, $startDate, $segment) {
                if ($isRearchivingEnabled) {
                    StaticContainer::get(ArchiveInvalidator::class)->scheduleReArchiving($idSites, null, null, $startDate, $segment);
                }
            }, sprintf(
                './console core:invalidate-report-data --sites=%s --dates=%s,today --segment=%d',
                is_array($idSites) ? implode(',', $idSites) : $idSites,
                $startDate->toString(),
                $idSegment
            ));
        }

        return $migrations;
    }

    /**
     * The segment is rearchived from where it would be when its definition is edited, see
     * process_new_segments_from, but not before the start of the current month.
     */
    private function getStartDate(SegmentArchiving $segmentArchiving, array $savedSegment, Date $startOfMonth): Date
    {
        try {
            $startDate = $segmentArchiving->getReArchiveSegmentStartDate($savedSegment);
        } catch (\Exception $e) {
            // a creation date such as 0000-00-00 00:00:00 is not a date Matomo accepts
            return $startOfMonth;
        }

        if (empty($startDate) || $startDate->isEarlier($startOfMonth)) {
            return $startOfMonth;
        }

        return Date::factory($startDate->toString());
    }

    /**
     * Like Segment, a definition may have been stored encoded, separators included, so it is parsed as is and
     * decoded. One that cannot be parsed either way has no condition.
     */
    private function hasAContinentCondition(string $definition): bool
    {
        foreach ([$definition, urldecode($definition)] as $definitionToParse) {
            try {
                $conditions = (new SegmentExpression($definitionToParse))->parseSubExpressions();
            } catch (\Exception $e) {
                continue;
            }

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

    public function doUpdate(Updater $updater)
    {
        $updater->executeMigrations(__FILE__, $this->getMigrations($updater));
    }
}
