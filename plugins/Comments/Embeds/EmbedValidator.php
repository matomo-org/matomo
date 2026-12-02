<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\Embeds;

use Piwik\Date;
use Piwik\Period;
use Piwik\Period\Factory as PeriodFactory;
use Piwik\Piwik;
use Piwik\Segment;
use Piwik\Site;

/**
 * Checks the reports attached to a new comment and turns them into what is stored: only parameters, never values.
 *
 * An embed as sent by the browser: `report` (the report's `uniqueId` from the report metadata), `metric`, `period`,
 * `date`, `segment` and, for tables, `limit`. The date is frozen: `yesterday` or `last7` are stored as the dates they
 * mean today.
 */
class EmbedValidator
{
    public const TYPE_KPI = 'kpi';
    public const TYPE_TABLE = 'table';

    public const MAX_EMBEDS = 3;

    /**
     * The most rows a table embed shows. Raise it to allow longer tables.
     */
    public const MAX_TABLE_LIMIT = 10;

    public const DEFAULT_TABLE_LIMIT = 5;

    /**
     * The longest date range a report can be attached for, in days (one year, leap years included). Longer ranges
     * are refused when attaching and shown as "not available" when stored earlier: they are expensive to archive.
     */
    public const MAX_RANGE_DAYS = 366;

    private const PERIODS = ['day', 'week', 'month', 'year', 'range'];

    private const MAX_SEGMENT_LENGTH = 2000;

    private ReportCatalog $catalog;

    public function __construct(ReportCatalog $catalog)
    {
        $this->catalog = $catalog;
    }

    /**
     * @param mixed $embeds a list of embeds, or its JSON
     * @return list<array<string, mixed>> the embeds to store
     * @throws \InvalidArgumentException
     */
    public function normalise(int $idSite, $embeds): array
    {
        if ($embeds === null || $embeds === '' || $embeds === []) {
            return [];
        }
        if (is_string($embeds)) {
            $embeds = json_decode($embeds, true);
        }
        if (!is_array($embeds) || !array_is_list($embeds)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidEmbed'));
        }
        if (count($embeds) > self::MAX_EMBEDS) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorTooManyEmbeds', [self::MAX_EMBEDS]));
        }

        $normalised = [];
        foreach ($embeds as $embed) {
            $normalised[] = $this->normaliseOne($idSite, $embed);
        }

        return $normalised;
    }

    /**
     * @param mixed $embed
     * @return array<string, mixed>
     */
    private function normaliseOne(int $idSite, $embed): array
    {
        if (!is_array($embed)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidEmbed'));
        }

        $period = $this->string($embed, 'period');
        if (!in_array($period, self::PERIODS, true)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidEmbed'));
        }
        [$period, $date] = $this->freezeDate($idSite, $period, $this->string($embed, 'date'));
        if (self::exceedsMaxRange($period, $date)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorEmbedRangeTooLong', [self::MAX_RANGE_DAYS]));
        }

        $segment = $this->string($embed, 'segment');
        if (strlen($segment) > self::MAX_SEGMENT_LENGTH) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidEmbed'));
        }
        if ($segment !== '') {
            // throws when the segment is invalid or the user may not use it
            new Segment($segment, [$idSite]);
        }

        $report = $this->catalog->findByUniqueId($idSite, $period, $date, $this->string($embed, 'report'));
        if ($report === null) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorEmbedReportNotFound'));
        }

        $type = ReportCatalog::embedTypeOf($report);
        $metrics = ReportCatalog::metricsOf($report);
        $metric = $this->string($embed, 'metric');
        if ($metric === '') {
            $metric = (string) array_key_first($metrics);
        }
        if (!isset($metrics[$metric])) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidEmbed'));
        }

        $limit = null;
        if ($type === self::TYPE_TABLE) {
            $limit = isset($embed['limit']) && $embed['limit'] !== '' ? $embed['limit'] : self::DEFAULT_TABLE_LIMIT;
            if (!is_numeric($limit) || (int) $limit != $limit || (int) $limit < 1 || (int) $limit > self::MAX_TABLE_LIMIT) {
                throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidEmbedLimit', [1, self::MAX_TABLE_LIMIT]));
            }
            $limit = (int) $limit;
        }

        $parameters = [];
        foreach ((array) ($report['parameters'] ?? []) as $name => $value) {
            $parameters[(string) $name] = is_scalar($value) ? $value : (string) json_encode($value);
        }

        return [
            'type' => $type,
            'module' => (string) $report['module'],
            'action' => (string) $report['action'],
            'parameters' => $parameters,
            'metric' => $metric,
            'period' => $period,
            'date' => $date,
            'segment' => $segment,
            'limit' => $limit,
        ];
    }

    /**
     * Whether a frozen period and date (see freezeDate()) is a range longer than {@see MAX_RANGE_DAYS}. A malformed
     * range counts as too long.
     */
    public static function exceedsMaxRange(string $period, string $date): bool
    {
        if ($period !== 'range') {
            return false;
        }
        $parts = explode(',', $date);
        if (count($parts) !== 2) {
            return true;
        }
        try {
            $start = Date::factory($parts[0]);
            $end = Date::factory($parts[1]);
        } catch (\Exception $e) {
            return true;
        }
        $days = (int) round(($end->getTimestamp() - $start->getTimestamp()) / 86400) + 1;

        return $days > self::MAX_RANGE_DAYS;
    }

    /**
     * The fixed period and dates a period and date mean now, in the website's timezone: `day` and `2026-04-29` for
     * a day, week, month or year (its first day), `range` and `2026-04-29,2026-05-05` for a range. Several periods
     * (`day` with `last7`, or `2026-04-01,2026-04-07`) become the range they cover.
     *
     * @return array{0: string, 1: string}
     */
    public function freezeDate(int $idSite, string $period, string $date): array
    {
        if ($date === '' || strlen($date) > 50) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidEmbed'));
        }

        try {
            PeriodFactory::checkPeriodIsEnabled($period);
            $timezone = Site::getTimezoneFor($idSite);
            if ($period !== 'range' && Period::isMultiplePeriod($date, $period)) {
                // the days, weeks... it covers, as one range
                $built = new Period\Range($period, $date, $timezone);
                $period = 'range';
            } else {
                $built = PeriodFactory::makePeriodFromQueryParams($timezone, $period, $date);
            }
        } catch (\Exception $e) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidEmbed'));
        }

        if ($period === 'range') {
            return ['range', $built->getDateStart()->toString() . ',' . $built->getDateEnd()->toString()];
        }

        return [$period, $built->getDateStart()->toString()];
    }

    /**
     * @param array<mixed> $embed
     */
    private function string(array $embed, string $key): string
    {
        $value = $embed[$key] ?? '';
        if (!is_scalar($value)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidEmbed'));
        }

        return trim((string) $value);
    }
}
