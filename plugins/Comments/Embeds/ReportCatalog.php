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
use Piwik\Container\StaticContainer;
use Piwik\Piwik;
use Piwik\Translation\Translator;

/**
 * The reports a user may attach to a comment: Matomo's report metadata for a website, read with the current user's
 * permissions. An embed may only point to a report that is listed here, so a stored embed can never be used to call
 * another API method.
 */
class ReportCatalog
{
    /**
     * Reports about all websites rather than the website of the conversation (All Websites dashboard).
     */
    private const CROSS_SITE_MODULES = ['MultiSites'];

    /**
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $cache = [];

    /**
     * @return array<int, array<string, mixed>> report metadata, sub-table reports excluded
     */
    public function getReports(int $idSite, string $period, string $date): array
    {
        // what a user may see is read with their permissions, and names are translated: one entry per user and language
        // (a bulk request can run sub-requests as different users)
        $key = $idSite . '|' . $period . '|' . $date . '|' . Piwik::getCurrentUserLogin() . '|' . StaticContainer::get(Translator::class)->getCurrentLanguage();
        if (!isset($this->cache[$key])) {
            $reports = Request::processRequest('API.getReportMetadata', [
                'idSite' => $idSite,
                'period' => $period,
                'date' => $date,
                'hideMetricsDoc' => 1,
                'showSubtableReports' => 0,
                'filter_limit' => -1,
            ], []);

            $this->cache[$key] = array_values(array_filter(is_array($reports) ? $reports : [], static function ($report): bool {
                return is_array($report)
                    && !empty($report['module']) && !empty($report['action'])
                    && !in_array($report['module'], self::CROSS_SITE_MODULES, true)
                    && empty($report['isSubtableReport'])
                    && (!empty($report['metrics']) || !empty($report['processedMetrics']));
            }));
        }

        return $this->cache[$key];
    }

    /**
     * The report with this module, action and parameters, or null when it is not available to the current user.
     *
     * @param array<string, string|int> $parameters
     * @return array<string, mixed>|null
     */
    public function find(int $idSite, string $period, string $date, string $module, string $action, array $parameters): ?array
    {
        foreach ($this->getReports($idSite, $period, $date) as $report) {
            if ($report['module'] === $module && $report['action'] === $action && self::sameParameters($report['parameters'] ?? [], $parameters)) {
                return $report;
            }
        }

        return null;
    }

    /**
     * The report with this unique id ({@see getReports()}'s `uniqueId`), or null.
     *
     * @return array<string, mixed>|null
     */
    public function findByUniqueId(int $idSite, string $period, string $date, string $uniqueId): ?array
    {
        foreach ($this->getReports($idSite, $period, $date) as $report) {
            if (($report['uniqueId'] ?? null) === $uniqueId) {
                return $report;
            }
        }

        return null;
    }

    /**
     * A report with a dimension is shown as a table; one without as a KPI.
     *
     * @param array<string, mixed> $report
     */
    public static function embedTypeOf(array $report): string
    {
        return empty($report['dimension']) ? EmbedValidator::TYPE_KPI : EmbedValidator::TYPE_TABLE;
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, string> metric => translated name
     */
    public static function metricsOf(array $report): array
    {
        $metrics = [];
        foreach (array_merge((array) ($report['metrics'] ?? []), (array) ($report['processedMetrics'] ?? [])) as $metric => $name) {
            if (is_string($metric) && $metric !== '' && is_scalar($name)) {
                $metrics[$metric] = (string) $name;
            }
        }

        return $metrics;
    }

    /**
     * @param mixed $a
     * @param mixed $b
     */
    private static function sameParameters($a, $b): bool
    {
        $a = is_array($a) ? array_map('strval', $a) : [];
        $b = is_array($b) ? array_map('strval', $b) : [];
        ksort($a);
        ksort($b);

        return $a === $b;
    }

    /**
     * Forgets what was read (tests).
     */
    public function reset(): void
    {
        $this->cache = [];
    }
}
