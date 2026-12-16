<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Unit\Survey;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\Feedback\Survey\MetricRule;

/**
 * @group Feedback
 * @group Survey
 */
class MetricRuleTest extends TestCase
{
    public function testAValidRuleIsReadWithItsArchiveRecord(): void
    {
        $rule = MetricRule::fromArray(['metric' => 'nb_pageviews', 'period' => 'month', 'date' => 'previous3', 'min' => 1000]);

        $this->assertNotNull($rule);
        $this->assertSame('Actions_nb_pageviews', $rule->getRecordName());
        $this->assertSame('month', $rule->getPeriod());
        $this->assertSame('previous3', $rule->getDate());
        $this->assertSame(1000, $rule->getMin());
    }

    public function testRulesReadingTheSameTotalShareAKey(): void
    {
        $a = MetricRule::fromArray(['metric' => 'nb_visits', 'period' => 'day', 'date' => 'previous7', 'min' => 1]);
        $b = MetricRule::fromArray(['metric' => 'nb_visits', 'period' => 'day', 'date' => 'previous7', 'min' => 500.5]);
        $c = MetricRule::fromArray(['metric' => 'nb_visits', 'period' => 'week', 'date' => 'previous7', 'min' => 1]);

        $this->assertSame($a->getTotalKey(), $b->getTotalKey());
        $this->assertNotSame($a->getTotalKey(), $c->getTotalKey());
    }

    /**
     * @dataProvider getValidDates
     */
    public function testSupportedDates(string $date, string $period = 'day'): void
    {
        $this->assertNotNull(MetricRule::fromArray(['metric' => 'nb_visits', 'period' => $period, 'date' => $date, 'min' => 1]));
    }

    public function getValidDates(): iterable
    {
        yield ['yesterday'];
        yield ['2026-11-30'];
        yield ['previous7'];
        yield ['previous365'];
        yield ['previous365', 'week'];
        yield ['previous120', 'month'];
        yield ['previous10', 'year'];
        yield ['2026-01-01,2026-12-31'];
        yield 'before the earliest date Matomo accepts' => ['1990-01-01,1990-01-02'];
        yield ['2026-12-01,2026-12-01'];
    }

    /**
     * @dataProvider getInvalidRules
     * @param mixed $rule
     */
    public function testRulesThatCannotBeEvaluatedAreRejected($rule): void
    {
        $this->assertNull(MetricRule::fromArray($rule));
    }

    public function getInvalidRules(): iterable
    {
        $valid = ['metric' => 'nb_visits', 'period' => 'day', 'date' => 'previous7', 'min' => 100];

        yield 'not an array' => ['nb_visits'];
        yield 'a list' => [array_values($valid)];
        yield 'empty' => [[]];
        yield 'unknown key' => [$valid + ['max' => 200]];
        yield 'no metric' => [array_diff_key($valid, ['metric' => 1])];
        yield 'no period' => [array_diff_key($valid, ['period' => 1])];
        yield 'no date' => [array_diff_key($valid, ['date' => 1])];
        yield 'no min' => [array_diff_key($valid, ['min' => 1])];
        yield 'unknown metric' => [['metric' => 'nb_foo'] + $valid];
        yield 'record name instead of metric' => [['metric' => 'Actions_nb_pageviews'] + $valid];
        yield 'unique visitors are not additive' => [['metric' => 'nb_uniq_visitors'] + $valid];
        yield 'users are not additive' => [['metric' => 'nb_users'] + $valid];
        yield 'conversion rate is a ratio' => [['metric' => 'conversion_rate'] + $valid];
        yield 'bounce rate is a ratio' => [['metric' => 'bounce_rate'] + $valid];
        yield 'revenue mixes currencies' => [['metric' => 'revenue'] + $valid];
        yield 'max actions is a maximum' => [['metric' => 'max_actions'] + $valid];
        yield 'metric not a string' => [['metric' => ['nb_visits']] + $valid];
        yield 'range period' => [['period' => 'range'] + $valid];
        yield 'unknown period' => [['period' => 'decade'] + $valid];
        yield 'period not a string' => [['period' => 1] + $valid];
        yield 'date not a string' => [['date' => 20261130] + $valid];
        yield 'malformed date' => [['date' => '30/11/2026'] + $valid];
        yield 'impossible date' => [['date' => '2026-02-30'] + $valid];
        yield 'previous0' => [['date' => 'previous0'] + $valid];
        yield 'today has not ended' => [['date' => 'today'] + $valid];
        yield 'lastN ends today' => [['date' => 'last7'] + $valid];
        yield 'the week of yesterday has not ended' => [['period' => 'week', 'date' => 'yesterday'] + $valid];
        yield 'too many periods' => [['date' => 'previous366'] + $valid];
        yield 'huge period count' => [['date' => 'previous100000000'] + $valid];
        yield 'more months than Matomo reads' => [['period' => 'month', 'date' => 'previous121'] + $valid];
        yield 'more years than Matomo reads' => [['period' => 'year', 'date' => 'previous11'] + $valid];
        yield 'previousN with a trailing newline' => [['date' => "previous7\n"] + $valid];
        yield 'date with a trailing newline' => [['date' => "2026-11-30\n"] + $valid];
        yield 'range with a trailing newline' => [['date' => "2026-11-01,2026-11-30\n"] + $valid];
        yield 'reversed range' => [['date' => '2026-12-31,2026-01-01'] + $valid];
        yield 'range too long' => [['date' => '2025-01-01,2026-12-31'] + $valid];
        yield 'three dates' => [['date' => '2026-01-01,2026-01-02,2026-01-03'] + $valid];
        yield 'relative range end' => [['date' => '2026-01-01,today'] + $valid];
        yield 'negative min' => [['min' => -1] + $valid];
        yield 'min as string' => [['min' => '100'] + $valid];
        yield 'min infinite' => [['min' => INF] + $valid];
        yield 'min NaN' => [['min' => NAN] + $valid];
        yield 'min null' => [['min' => null] + $valid];
    }
}
