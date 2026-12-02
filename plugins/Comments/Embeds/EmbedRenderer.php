<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\Embeds;

use Piwik\API\Request;
use Piwik\Context;
use Piwik\DataTable;
use Piwik\NumberFormatter;
use Piwik\Period\Factory as PeriodFactory;
use Piwik\Plugin\ReportsProvider;
use Piwik\Segment;
use Piwik\SettingsPiwik;
use Piwik\Site;
use Piwik\Url;
use Psr\Log\LoggerInterface;

/**
 * The live data of an embed, read with the permissions of the current user for the frozen period, date and segment.
 * Anything that prevents it (report gone, plugin deactivated, invalid segment, no access) gives "not available".
 */
class EmbedRenderer
{
    /**
     * A KPI's sparkline shows at least this many days, so that a single day still has a trend.
     */
    private const MIN_SPARKLINE_DAYS = 30;

    private ReportCatalog $catalog;

    private LoggerInterface $logger;

    public function __construct(ReportCatalog $catalog, LoggerInterface $logger)
    {
        $this->catalog = $catalog;
        $this->logger = $logger;
    }

    /**
     * @param array<string, mixed> $embed a stored embed
     * @return array<string, mixed> `available: false`, or the data to show
     */
    public function render(int $idSite, array $embed): array
    {
        if (EmbedValidator::exceedsMaxRange((string) ($embed['period'] ?? ''), (string) ($embed['date'] ?? ''))) {
            // stored before the cap existed (or changed in the database): no report is requested
            return ['available' => false];
        }

        try {
            $report = $this->findReport($idSite, $embed);
            if ($report === null) {
                return ['available' => false];
            }

            $data = $embed['type'] === EmbedValidator::TYPE_TABLE
                ? $this->renderTable($idSite, $embed, $report)
                : $this->renderKpi($idSite, $embed, $report);

            return ['available' => true] + $this->describe($idSite, $embed, $report) + $data;
        } catch (\Throwable $e) {
            // the report, its plugin or the segment is gone, or the viewer may not see it: never an error in the thread
            $this->logger->debug('Comments: embed not available: {exception}', ['exception' => $e]);

            return ['available' => false];
        }
    }

    /**
     * @param array<string, mixed> $embed
     * @return array<string, mixed>|null
     */
    private function findReport(int $idSite, array $embed): ?array
    {
        $parameters = is_array($embed['parameters'] ?? null) ? $embed['parameters'] : [];
        $report = $this->catalog->find($idSite, (string) $embed['period'], (string) $embed['date'], (string) $embed['module'], (string) $embed['action'], $parameters);
        if ($report === null || ReportCatalog::embedTypeOf($report) !== $embed['type'] || !isset(ReportCatalog::metricsOf($report)[$embed['metric']])) {
            return null;
        }
        if ((string) $embed['segment'] !== '') {
            new Segment((string) $embed['segment'], [$idSite]);
        }

        return $report;
    }

    /**
     * @param array<string, mixed> $embed
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function describe(int $idSite, array $embed, array $report): array
    {
        return [
            'type' => $embed['type'],
            'reportName' => (string) $report['name'],
            'category' => (string) ($report['category'] ?? ''),
            'metric' => (string) $embed['metric'],
            'metricName' => ReportCatalog::metricsOf($report)[$embed['metric']],
            'dimensionName' => (string) ($report['dimension'] ?? ''),
            'periodLabel' => $this->periodLabel($idSite, $embed),
            'limit' => $embed['limit'],
            'maxLimit' => EmbedValidator::MAX_TABLE_LIMIT,
            'reportUrl' => $this->reportUrl($idSite, $embed),
        ];
    }

    /**
     * @param array<string, mixed> $embed
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function renderKpi(int $idSite, array $embed, array $report): array
    {
        $metric = (string) $embed['metric'];
        $current = $this->fetch($idSite, $embed, (string) $embed['period'], (string) $embed['date'], ['format_metrics' => 0]);
        $formatted = $this->fetch($idSite, $embed, (string) $embed['period'], (string) $embed['date'], ['format_metrics' => 1]);
        [$previousPeriod, $previousDate] = $this->previousPeriod($idSite, (string) $embed['period'], (string) $embed['date']);
        $previous = $this->fetch($idSite, $embed, $previousPeriod, $previousDate, ['format_metrics' => 0]);

        $value = $this->firstRowValue($current, $metric);
        $previousValue = $this->firstRowValue($previous, $metric);

        $change = null;
        if (is_numeric($value) && is_numeric($previousValue) && (float) $previousValue != 0.0) {
            $change = ((float) $value - (float) $previousValue) / abs((float) $previousValue);
        }

        return [
            'value' => $this->displayValue($this->firstRowValue($formatted, $metric)),
            'change' => $change === null ? null : NumberFormatter::getInstance()->formatPercent(round($change * 100, 1), 1, 0),
            'changeDirection' => $change === null ? null : ($change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat')),
            'sparkline' => $this->sparklineParams($idSite, $embed),
        ];
    }

    /**
     * @param array<string, mixed> $embed
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function renderTable(int $idSite, array $embed, array $report): array
    {
        $metric = (string) $embed['metric'];
        $table = $this->fetch($idSite, $embed, (string) $embed['period'], (string) $embed['date'], [
            'format_metrics' => 1,
            'filter_limit' => (int) $embed['limit'],
            'filter_sort_column' => $metric,
            'filter_sort_order' => 'desc',
            'flat' => 1,
        ]);

        $rows = [];
        if ($table instanceof DataTable) {
            foreach ($table->getRows() as $row) {
                if (count($rows) >= (int) $embed['limit']) {
                    break;
                }
                $rows[] = [
                    'label' => $this->displayValue($row->getColumn('label')),
                    'value' => $this->displayValue($row->getColumn($metric)),
                ];
            }
        }

        return ['rows' => $rows];
    }

    /**
     * @param array<string, mixed> $embed
     * @param array<string, mixed> $extra
     * @return DataTable\DataTableInterface|null the report's data
     */
    private function fetch(int $idSite, array $embed, string $period, string $date, array $extra)
    {
        $parameters = is_array($embed['parameters'] ?? null) ? $embed['parameters'] : [];
        $processed = $this->withOwnSegment((string) $embed['segment'], static fn () => Request::processRequest('API.getProcessedReport', array_merge($parameters, [
            'idSite' => $idSite,
            'period' => $period,
            'date' => $date,
            'apiModule' => $embed['module'],
            'apiAction' => $embed['action'],
            'apiParameters' => $parameters,
            'segment' => (string) $embed['segment'],
            'showTimer' => 0,
            'hideMetricsDoc' => 1,
            'disable_queued_filters' => 0,
        ], $extra), []));

        $data = is_array($processed) ? ($processed['reportData'] ?? null) : null;

        return $data instanceof DataTable\DataTableInterface ? $data : null;
    }

    /**
     * Runs a report request with the embed's own segment, also when it is empty (all visits). The report request inside
     * API.getProcessedReport fills in missing parameters from the current HTTP request: from `$_GET` and `$_POST`, and
     * the segment from the raw query string. A segment of the page the comment is viewed on must not leak into the
     * embed, so both are set for the call and restored afterwards.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withOwnSegment(string $segment, callable $callback)
    {
        $hadQueryString = array_key_exists('QUERY_STRING', $_SERVER);
        $queryString = (string) ($_SERVER['QUERY_STRING'] ?? '');
        if ($queryString !== '') {
            parse_str($queryString, $query);
            unset($query['segment']);
            $_SERVER['QUERY_STRING'] = http_build_query($query);
        }

        try {
            return Context::executeWithQueryParameters(['segment' => $segment], $callback);
        } finally {
            if ($hadQueryString) {
                $_SERVER['QUERY_STRING'] = $queryString;
            } else {
                unset($_SERVER['QUERY_STRING']);
            }
        }
    }

    /**
     * @return mixed
     */
    private function firstRowValue(?DataTable\DataTableInterface $table, string $metric)
    {
        if (!$table instanceof DataTable) {
            return null;
        }
        $row = $table->getFirstRow();

        return $row ? $row->getColumn($metric) : null;
    }

    /**
     * @param mixed $value
     */
    private function displayValue($value): string
    {
        if ($value === false || $value === null || $value === '') {
            return '-';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @return array{0: string, 1: string} the period and date just before the embed's
     */
    private function previousPeriod(int $idSite, string $period, string $date): array
    {
        $built = PeriodFactory::build($period, $date, Site::getTimezoneFor($idSite));
        $start = $built->getDateStart();

        if ($period === 'range') {
            $days = (int) round(($built->getDateEnd()->getTimestamp() - $start->getTimestamp()) / 86400) + 1;
            $previousEnd = $start->subDay(1);

            return ['range', $previousEnd->subDay($days - 1)->toString() . ',' . $previousEnd->toString()];
        }

        return [$period, $start->subPeriod(1, $period)->toString()];
    }

    /**
     * The sparkline of a KPI: the metric per day over the embed's dates (per month for a year), at least the last 30
     * days.
     *
     * @param array<string, mixed> $embed
     * @return array<string, mixed>
     */
    private function sparklineParams(int $idSite, array $embed): array
    {
        $built = PeriodFactory::build((string) $embed['period'], (string) $embed['date'], Site::getTimezoneFor($idSite));
        $start = $built->getDateStart();
        $end = $built->getDateEnd();
        $period = $embed['period'] === 'year' ? 'month' : 'day';

        if ($period === 'day') {
            $earliest = $end->subDay(self::MIN_SPARKLINE_DAYS - 1);
            if ($earliest->isEarlier($start)) {
                $start = $earliest;
            }
        }

        $parameters = is_array($embed['parameters'] ?? null) ? $embed['parameters'] : [];

        return array_merge($parameters, [
            'module' => $embed['module'],
            'action' => $embed['action'],
            'idSite' => $idSite,
            'period' => $period,
            'date' => $start->toString() . ',' . $end->toString(),
            'segment' => (string) $embed['segment'],
            'columns' => $embed['metric'],
        ]);
    }

    /**
     * @param array<string, mixed> $embed
     */
    private function periodLabel(int $idSite, array $embed): string
    {
        $built = PeriodFactory::build((string) $embed['period'], (string) $embed['date'], Site::getTimezoneFor($idSite));

        return $built->getLocalizedShortString();
    }

    /**
     * The full report with the same period, date and segment: its reporting page when it has one, the widget
     * otherwise.
     *
     * @param array<string, mixed> $embed
     */
    private function reportUrl(int $idSite, array $embed): string
    {
        $parameters = is_array($embed['parameters'] ?? null) ? $embed['parameters'] : [];
        $base = [
            'idSite' => $idSite,
            'period' => $embed['period'],
            'date' => $embed['date'],
        ];
        $segment = (string) $embed['segment'];

        [$category, $subcategory] = $this->reportPage((string) $embed['module'], (string) $embed['action'], $parameters);
        $piwikUrl = SettingsPiwik::getPiwikUrl();

        if ($category !== '' && $subcategory !== '') {
            $hash = $base + ['category' => $category, 'subcategory' => $subcategory];
            if ($segment !== '') {
                $hash['segment'] = $segment;
            }

            return $piwikUrl . 'index.php?' . Url::getQueryStringFromParameters(['module' => 'CoreHome', 'action' => 'index'] + $base)
                . '#?' . Url::getQueryStringFromParameters($hash);
        }

        return $piwikUrl . 'index.php?' . Url::getQueryStringFromParameters(array_merge([
            'module' => 'Widgetize',
            'action' => 'iframe',
            'moduleToWidgetize' => $embed['module'],
            'actionToWidgetize' => $embed['action'],
            'widget' => 1,
            'disableLink' => 1,
        ], $base, $parameters, $segment !== '' ? ['segment' => $segment] : []));
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array{0: string, 1: string} the category and subcategory of the report's page, empty when unknown
     */
    private function reportPage(string $module, string $action, array $parameters): array
    {
        $report = ReportsProvider::factory($module, $action);
        if ($report === null) {
            return ['', ''];
        }

        $category = (string) $report->getCategoryId();
        $subcategory = (string) $report->getSubcategoryId();
        // a report of one goal lives on that goal's page
        if (isset($parameters['idGoal']) && is_numeric($parameters['idGoal']) && $category === 'Goals_Goals') {
            $subcategory = (string) $parameters['idGoal'];
        } elseif (isset($parameters['idGoal']) && in_array((string) $parameters['idGoal'], ['ecommerceOrder', 'ecommerceAbandonedCart'], true)) {
            $category = 'Goals_Ecommerce';
            $subcategory = 'General_Overview';
        }

        return [$category, $subcategory];
    }
}
