<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\ViewDataTable;

use Piwik\ArchiveProcessor\PluginsArchiver;
use Piwik\DataTable;
use Piwik\Metrics;
use Piwik\Piwik;
use Piwik\Plugin\ViewDataTable;
use Piwik\SettingsPiwik;

/**
 * Labels the unique visitors and users columns of views whose values may have been estimated.
 *
 * @internal
 */
final class EstimatedUniques
{
    /**
     * Returns the suffix of a unique visitors or users column, eg `_returning` for `nb_uniq_visitors_returning` and
     * `''` for `nb_users`, or null for any other column. VisitFrequency.get and AIAgents.get suffix their columns
     * like this.
     */
    public static function getColumnSuffix(string $columnName): ?string
    {
        // a percent of the report total isn't a count of its own
        if (!preg_match('/^nb_(?:uniq_visitors|users)(?!.*_percent_of_total$)(_[a-z_]+)?$/', $columnName, $matches)) {
            return null;
        }

        return $matches[1] ?? '';
    }

    /**
     * Returns true if a unique visitors or users column is missing from a row because its period has visits but
     * no count or estimate, as VisitsSummary.get leaves it out. Its value is unknown, not 0.
     *
     * @param array<string, mixed> $rowColumns
     */
    public static function isLeftOut(array $rowColumns, string $columnName): bool
    {
        $suffix = self::getColumnSuffix($columnName);

        return $suffix !== null
            && !isset($rowColumns[$columnName])
            && !empty($rowColumns['nb_visits' . $suffix])
            && SettingsPiwik::isUniqueVisitorsEstimateEnabled();
    }

    /**
     * Labels for the unique visitors and users columns of periods where they are estimated.
     *
     * @return array<string, string>
     */
    public static function getMetricTranslations(): array
    {
        return [
            'nb_uniq_visitors' => Piwik::translate('VisitsSummary_ColumnNbUniqVisitorsEstimated'),
            'nb_users' => Piwik::translate('VisitsSummary_ColumnNbUsersEstimated'),
        ];
    }

    /**
     * Labels the unique visitors and users metrics of report metadata with `$estimated` for periods where they are
     * estimated. Report metadata doesn't read any data, so this follows the setting and the period only.
     *
     * @param array<string, string> $metrics
     * @param array<string, string> $estimated
     * @return array<string, string>
     */
    public static function labelMetadataMetrics(array $metrics, string $period, array $estimated): array
    {
        if (!SettingsPiwik::isUniqueVisitorsEstimated($period)) {
            return $metrics;
        }

        return array_replace($metrics, array_intersect_key($estimated, $metrics));
    }

    /**
     * Labels the metrics of the report metadata a report has just built.
     *
     * @param array<int, array<string, mixed>> $reports
     * @param array<string, mixed> $infos as passed to `Report::configureReportMetadata()`
     * @param array<string, string> $estimated the label of each estimated metric
     * @return array<int, array<string, mixed>>
     */
    public static function labelReportsMetadata(array $reports, array $infos, array $estimated): array
    {
        $period = (string) ($infos['period'] ?? '');

        foreach ($reports as &$report) {
            $report['metrics'] = self::labelMetadataMetrics($report['metrics'], $period, $estimated);
        }

        return $reports;
    }

    /**
     * Adds the flag to the columns requested from `VisitsSummary.get` when they include a unique count, so views
     * can label it. Returns true if it was added, and the caller has to remove it from its result again.
     *
     * @param string[] $columns
     */
    public static function addFlagToRequestedColumns(array &$columns): bool
    {
        if (
            !array_intersect(['nb_uniq_visitors', 'nb_users'], $columns)
            || in_array(PluginsArchiver::UNIQUES_ESTIMATED_METRIC, $columns, true)
        ) {
            return false;
        }

        $columns[] = PluginsArchiver::UNIQUES_ESTIMATED_METRIC;

        return true;
    }

    /**
     * Labels each unique visitors and users column of a view with `$estimated` when at least one of its periods
     * has the matching `uniques_estimated` flag set, and with `$counted` otherwise.
     *
     * @param array<string, string> $estimated
     * @param array<string, string>|null $counted the default metric translations when not set
     */
    public static function labelFromData(ViewDataTable $view, array $estimated, ?array $counted = null): void
    {
        $view->config->addTranslations($counted ?? array_intersect_key(Metrics::getDefaultMetricTranslations(), $estimated));

        // a priority filter, so it reads the flag before the columns that weren't requested are removed. A graph
        // runs it once per period, so one estimated period labels the column
        $view->config->filters[] = [function (DataTable $table) use ($view, $estimated): void {
            $row = $table->getFirstRow();
            if (!$row) {
                return;
            }

            $view->config->addTranslations(array_filter($estimated, function ($column) use ($row) {
                return self::isEstimated($row, $column);
            }, ARRAY_FILTER_USE_KEY));
        }, [], true];
    }

    /**
     * Returns true if a unique visitors or users column of a row was estimated, for the row's own period or for
     * one of the periods it is compared with.
     */
    public static function isEstimated(DataTable\Row $row, string $columnName): bool
    {
        $flag = PluginsArchiver::UNIQUES_ESTIMATED_METRIC . self::getColumnSuffix($columnName);
        if (!empty($row->getColumn($flag))) {
            return true;
        }

        $comparisons = $row->getComparisons();
        foreach ($comparisons ? $comparisons->getRows() : [] as $comparedRow) {
            if (!empty($comparedRow->getColumn($flag))) {
                return true;
            }
        }

        return false;
    }
}
