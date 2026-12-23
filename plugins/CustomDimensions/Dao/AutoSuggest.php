<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CustomDimensions\Dao;

use Piwik\API\Request;
use Piwik\DataTable;
use Piwik\Date;
use Piwik\Metrics;
use Piwik\Plugins\API\SegmentMetadata;
use Piwik\Plugins\CustomDimensions\Archiver;

class AutoSuggest
{
    /**
     * @param array $dimension
     * @param int $idSite
     * @param int $maxValuesToReturn
     * @return array
     */
    public function getMostUsedActionDimensionValues($dimension, $idSite, $maxValuesToReturn)
    {
        $period = SegmentMetadata::getSuggestedValuesLookBackPeriod();
        if ($period === null) {
            // none of the periods able to cover the last months is enabled for the API
            return [];
        }

        // we use first day from the month so it only needs to aggregate archives of two/three months and no weeks etc
        $date = Date::now()->subMonth(2)->setDay(1)->toString() . ',today';
        $request = array(
            'idDimension' => $dimension['idcustomdimension'],
            'idSite' => $idSite,
            'period' => $period,
            'date' => $date,
            'disable_queued_filters' => 1,
        );

        if ($period === 'range') {
            /** @var DataTable $report */
            $report = Request::processRequest('CustomDimensions.getCustomDimension', $request + array(
                'filter_offset' => 0,
                'filter_limit' => $maxValuesToReturn,
            ), array());
        } else {
            // when range is disabled the date range is split into one report per month (or year), which we sum up
            // before limiting so the most used values over the whole date range are returned
            /** @var DataTable\Map $reports */
            $reports = Request::processRequest('CustomDimensions.getCustomDimension', $request + array(
                'filter_limit' => -1,
            ), array());

            $report = new DataTable();
            foreach ($reports->getDataTables() as $periodReport) {
                $report->addDataTable($periodReport);
            }
            // the "not defined" row is removed below, so it must not take one of the returned places
            $notDefinedRowId = $report->getRowIdFromLabel(Archiver::LABEL_CUSTOM_VALUE_NOT_DEFINED);
            if ($notDefinedRowId !== false) {
                $report->deleteRow($notDefinedRowId);
            }
            // archived reports are sorted by visits, so we do the same for the summed report (its columns are not
            // renamed as queued filters are disabled)
            $report->filter('Sort', array(Metrics::INDEX_NB_VISITS));
            $report->filter('Limit', array(0, $maxValuesToReturn));
        }

        $labels = $report->getColumn('label');
        $notDefinedKey = array_search(Archiver::LABEL_CUSTOM_VALUE_NOT_DEFINED, $labels);
        if ($notDefinedKey !== false) {
            unset($labels[$notDefinedKey]);
            $labels = array_values($labels);
        }

        return $labels;
    }
}
