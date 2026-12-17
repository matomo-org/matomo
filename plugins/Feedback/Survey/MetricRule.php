<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\Survey;

/**
 * One entry of a campaign's `metrics`, checked: `{"metric": "nb_visits", "period": "day",
 * "date": "previous7", "min": 1000}` matches when the metric, summed over every website and every
 * period the date covers, is at least `min`.
 *
 * The rule comes from the Marketplace, so nothing in it reaches a query unchecked: the metric is
 * looked up in a fixed list of archive records, and the period and date accept a small grammar
 * with a bounded number of periods. A rule that does not fit, including one with a key this
 * version does not know, cannot be evaluated and never matches.
 *
 * Only counts are supported: summed over websites and periods they stay correct. Rates, averages,
 * unique visitors and revenue (whose currency differs between websites) do not.
 *
 * @internal
 */
final class MetricRule
{
    /**
     * Supported metric names, as the Marketplace sends them, and the numeric archive record each
     * one is read from.
     */
    public const METRICS = [
        'nb_visits' => 'nb_visits',
        'nb_actions' => 'nb_actions',
        'nb_visits_converted' => 'nb_visits_converted',
        'bounce_count' => 'bounce_count',
        'sum_visit_length' => 'sum_visit_length',
        'nb_pageviews' => 'Actions_nb_pageviews',
        'nb_downloads' => 'Actions_nb_downloads',
        'nb_outlinks' => 'Actions_nb_outlinks',
        'nb_searches' => 'Actions_nb_searches',
        'nb_conversions' => 'Goal_nb_conversions',
    ];

    public const PERIODS = ['day', 'week', 'month', 'year'];

    /**
     * Enough for a year of days, and bounds what one rule can make the evaluation read.
     */
    public const MAX_PERIODS = 365;

    /**
     * The most `previousN` periods Matomo reads, where it is fewer than MAX_PERIODS: a larger N
     * would silently cover fewer periods (see Range::getMaxN()).
     */
    private const MAX_PREVIOUS_PERIODS = ['month' => 120, 'year' => 10];

    private const KEYS = ['metric', 'period', 'date', 'min'];

    private string $recordName;
    private string $period;
    private string $date;

    /**
     * @var int|float
     */
    private $min;

    /**
     * @param int|float $min
     */
    private function __construct(string $recordName, string $period, string $date, $min)
    {
        $this->recordName = $recordName;
        $this->period = $period;
        $this->date = $date;
        $this->min = $min;
    }

    /**
     * @param mixed $rule one entry of a campaign's `metrics`, as the Marketplace sent it
     * @return self|null null when the rule cannot be evaluated
     */
    public static function fromArray($rule): ?self
    {
        if (!is_array($rule) || array_is_list($rule) || array_diff(array_keys($rule), self::KEYS) !== []) {
            return null;
        }

        $metric = $rule['metric'] ?? null;
        $period = $rule['period'] ?? null;
        $date = $rule['date'] ?? null;
        $min = $rule['min'] ?? null;

        if (
            !is_string($metric)
            || !isset(self::METRICS[$metric])
            || !in_array($period, self::PERIODS, true)
            || !is_string($date)
            || !self::isSupportedDate($date, $period)
            || ('yesterday' === $date && 'day' !== $period)
            || !(is_int($min) || is_float($min))
            || !is_finite((float) $min)
            || $min < 0
        ) {
            return null;
        }

        return new self(self::METRICS[$metric], $period, $date, $min);
    }

    /**
     * `yesterday`, `YYYY-MM-DD`, `previousN` with N from 1 to MAX_PERIODS (to 120 for `month` and 10
     * for `year`), or `YYYY-MM-DD,YYYY-MM-DD` spanning at most MAX_PERIODS days. `today` and `lastN`
     * are not supported: they cover a period that has not ended, whose archive is never complete,
     * and so does `yesterday` for any period but `day`. An explicit date in a period that has not ended
     * is accepted: a single period's rule does not match until it has ended, and a range counts only
     * its periods that have ended.
     */
    private static function isSupportedDate(string $date, string $period): bool
    {
        if ($date === 'yesterday') {
            return true;
        }

        // D: without it, $ also matches before a trailing newline
        if (preg_match('/^previous(\d{1,3})$/D', $date, $matches)) {
            return (int) $matches[1] >= 1 && (int) $matches[1] <= (self::MAX_PREVIOUS_PERIODS[$period] ?? self::MAX_PERIODS);
        }

        $dates = explode(',', $date);
        if (count($dates) > 2) {
            return false;
        }

        foreach ($dates as $day) {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $matches) || !checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
                return false;
            }
        }

        if (count($dates) === 1) {
            return true;
        }

        // not Date::factory(), which throws for dates before 1991-08-06 and so would fail the whole list
        $days = (gmmktime(0, 0, 0, ...self::monthDayYear($dates[1])) - gmmktime(0, 0, 0, ...self::monthDayYear($dates[0]))) / 86400;

        // a span of days bounds the number of periods of any of the supported period types
        return $days >= 0 && $days < self::MAX_PERIODS;
    }

    /**
     * @return array{int, int, int}
     */
    private static function monthDayYear(string $day): array
    {
        [$year, $month, $dayOfMonth] = array_map('intval', explode('-', $day));

        return [$month, $dayOfMonth, $year];
    }

    public function getRecordName(): string
    {
        return $this->recordName;
    }

    public function getPeriod(): string
    {
        return $this->period;
    }

    public function getDate(): string
    {
        return $this->date;
    }

    /**
     * @return int|float
     */
    public function getMin()
    {
        return $this->min;
    }

    /**
     * The same for every rule that reads the same total, so that it is read only once.
     */
    public function getTotalKey(): string
    {
        return $this->recordName . '|' . $this->period . '|' . $this->date;
    }
}
