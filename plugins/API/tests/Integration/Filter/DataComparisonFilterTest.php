<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\API\tests\Integration\Filter;

use Piwik\Config;
use Piwik\Http\BadRequestException;
use Piwik\Plugins\API\Filter\DataComparisonFilter;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group API
 * @group DataComparisonFilter
 */
class DataComparisonFilterTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        Config::getInstance()->General['data_comparison_segment_limit'] = 3;
        Config::getInstance()->General['data_comparison_period_limit'] = 3;
    }

    /**
     * @dataProvider getComparisonsWithinLimits
     *
     * @param array<string, mixed> $request
     */
    public function testCheckCompareParamsAreWithinLimitsAcceptsComparisonsWithinTheLimits(array $request): void
    {
        DataComparisonFilter::checkCompareParamsAreWithinLimits($request);

        $this->addToAssertionCount(1);
    }

    public static function getComparisonsWithinLimits(): iterable
    {
        yield 'no comparison' => [self::makeRequest([], [], [])];
        yield 'one segment and one period' => [
            self::makeRequest(['browserCode==ff'], ['month'], ['2020-01-01']),
        ];
        yield 'segments and periods at the limit' => [
            self::makeRequest(
                ['browserCode==ff', 'deviceType==smartphone', 'visitorType==returning'],
                ['day', 'week', 'month'],
                ['2020-01-01', '2020-01-06', '2020-02-01']
            ),
        ];
    }

    /**
     * @dataProvider getComparisonsNotWithinLimits
     *
     * @param array<string, mixed> $request
     */
    public function testCheckCompareParamsAreWithinLimitsRejectsComparisonsNotWithinTheLimits(array $request, string $message): void
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage($message);

        DataComparisonFilter::checkCompareParamsAreWithinLimits($request);
    }

    public static function getComparisonsNotWithinLimits(): iterable
    {
        yield 'more segments than the limit' => [
            self::makeRequest(
                ['browserCode==ff', 'deviceType==smartphone', 'visitorType==returning', 'countryCode==fr'],
                ['month'],
                ['2020-01-01']
            ),
            'General_MaximumNumberOfSegmentsComparedIs',
        ];
        yield 'more periods than the limit' => [
            self::makeRequest(
                ['browserCode==ff'],
                ['day', 'week', 'month', 'year'],
                ['2020-01-01', '2020-01-06', '2020-02-01', '2019-01-01']
            ),
            'General_MaximumNumberOfPeriodsComparedIs',
        ];
        yield 'more periods than dates' => [
            self::makeRequest(['browserCode==ff'], ['day', 'week'], ['2020-01-01']),
            'General_CompareDatesParamMustMatchComparePeriods',
        ];
        yield 'more dates than periods' => [
            self::makeRequest(['browserCode==ff'], ['day'], ['2020-01-01', '2020-01-06']),
            'General_CompareDatesParamMustMatchComparePeriods',
        ];
    }

    public function testCheckCompareParamsAreWithinLimitsRequiresLimitsGreaterThanOne(): void
    {
        Config::getInstance()->General['data_comparison_period_limit'] = 1;

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('data_comparison_period_limit INI config option must be greater than 1');

        DataComparisonFilter::checkCompareParamsAreWithinLimits(self::makeRequest([], [], []));
    }

    /**
     * @return array<string, mixed>
     */
    private static function makeRequest(array $compareSegments, array $comparePeriods, array $compareDates): array
    {
        return [
            'idSite' => 1,
            'period' => 'day',
            'date' => '2020-01-15',
            'segment' => '',
            'compareSegments' => $compareSegments,
            'comparePeriods' => $comparePeriods,
            'compareDates' => $compareDates,
        ];
    }
}
