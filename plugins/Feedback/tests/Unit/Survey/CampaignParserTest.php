<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Unit\Survey;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\Feedback\Survey\CampaignParser;

/**
 * @group Feedback
 * @group Survey
 */
class CampaignParserTest extends TestCase
{
    private CampaignParser $parser;

    public function setUp(): void
    {
        parent::setUp();

        $this->parser = new CampaignParser();
    }

    public function testParseKeepsEnabledCampaignsOfTheContractFixtureInOrder(): void
    {
        $parsed = $this->parser->parse((string) file_get_contents(__DIR__ . '/../../resources/survey-campaigns/mixed-priority.json'));

        $this->assertSame(12, $parsed['invitationIntervalMonths']);
        // reports-2027 is disabled
        $this->assertSame(['cloud-2027-q2', 'pp-2027-q1'], array_column($parsed['campaigns'], 'id'));
        $this->assertSame([
            'id' => 'pp-2027-q1',
            'priority' => 1,
            'enabled' => true,
            'endDate' => '2027-03-31',
            'bannerText' => 'Help us improve premium plugins',
            'ctaText' => '',
            'surveyUrl' => 'https://example-survey-tool.com/s/abc',
            'userTypes' => ['admin', 'superuser'],
            'instanceTypes' => ['onpremise'],
            'plugins' => ['active' => [], 'inactive' => [], 'noPremiumPlugins' => true],
            'metrics' => [['metric' => 'nb_actions', 'period' => 'day', 'date' => 'previous7', 'min' => 100000]],
            'percentage' => 30,
        ], $parsed['campaigns'][1]);
    }

    public function testParseKeepsOnlyTheFirstCampaignWithAnId(): void
    {
        $parsed = $this->parser->parse((string) json_encode(['campaigns' => [
            self::campaign(['id' => 'a', 'surveyUrl' => 'https://example.com/1']),
            self::campaign(['id' => 'b', 'surveyUrl' => 'https://example.com/2']),
            self::campaign(['id' => 'a', 'surveyUrl' => 'https://example.com/3']),
        ]]));

        $this->assertSame(['a', 'b'], array_column($parsed['campaigns'], 'id'));
        $this->assertSame('https://example.com/1', $parsed['campaigns'][0]['surveyUrl']);
    }

    public function testParseKeepsACampaignWithAnUnknownFieldWithoutIt(): void
    {
        $parsed = $this->parser->parse((string) json_encode([
            'campaigns' => [self::campaign(['futureField' => 'x'])],
        ]));

        $this->assertSame([self::campaign()], $parsed['campaigns']);
    }

    public function testParseIgnoresUnknownResponseFields(): void
    {
        $parsed = $this->parser->parse((string) json_encode([
            'invitationIntervalMonths' => 6,
            'somethingNew' => true,
            'campaigns' => [self::campaign()],
        ]));

        $this->assertSame(6, $parsed['invitationIntervalMonths']);
        $this->assertSame([self::campaign()], $parsed['campaigns']);
    }

    /**
     * @dataProvider getInvalidInvitationIntervals
     * @param mixed $value
     */
    public function testParseFallsBackTo12MonthsForAMissingOrInvalidInterval($value): void
    {
        $data = ['campaigns' => []];

        if (null !== $value) {
            $data['invitationIntervalMonths'] = $value;
        }

        $this->assertSame(12, $this->parser->parse((string) json_encode($data))['invitationIntervalMonths']);
    }

    public static function getInvalidInvitationIntervals(): iterable
    {
        yield 'missing' => [null];
        yield 'zero' => [0];
        yield 'negative' => [-3];
        yield 'string' => ['6'];
        yield 'float' => [6.5];
    }

    /**
     * @dataProvider getInvalidResponses
     */
    public function testParseRejectsAResponseThatIsNotTheExpectedObject(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->parser->parse($json);
    }

    public static function getInvalidResponses(): iterable
    {
        yield 'empty' => [''];
        yield 'not json' => ['<html>Maintenance</html>'];
        yield 'truncated' => ['{"campaigns": [{"id": "a"'];
        yield 'list' => ['[]'];
        yield 'scalar' => ['"campaigns"'];
        yield 'no campaigns' => ['{"invitationIntervalMonths": 12}'];
        yield 'campaigns not a list' => ['{"campaigns": {"a": {}}}'];
    }

    /**
     * @dataProvider getInvalidCampaigns
     * @param mixed $campaign
     */
    public function testParseDropsAnInvalidCampaignAndKeepsTheOthers($campaign): void
    {
        $parsed = $this->parser->parse((string) json_encode([
            'campaigns' => [self::campaign(['id' => 'first']), $campaign, self::campaign(['id' => 'last'])],
        ]));

        $this->assertSame(['first', 'last'], array_column($parsed['campaigns'], 'id'));
    }

    public static function getInvalidCampaigns(): iterable
    {
        $campaign = self::campaign();
        $without = function (string $field) use ($campaign) {
            unset($campaign[$field]);

            return $campaign;
        };

        yield 'disabled' => [array_merge($campaign, ['enabled' => false])];
        yield 'enabled missing' => [$without('enabled')];
        yield 'enabled not a boolean' => [array_merge($campaign, ['enabled' => 1])];
        yield 'id missing' => [$without('id')];
        yield 'id empty' => [array_merge($campaign, ['id' => ' '])];
        yield 'id not a string' => [array_merge($campaign, ['id' => 5])];
        yield 'endDate missing' => [$without('endDate')];
        yield 'endDate in another format' => [array_merge($campaign, ['endDate' => '31.03.2027'])];
        yield 'endDate not a real date' => [array_merge($campaign, ['endDate' => '2027-02-30'])];
        yield 'percentage missing' => [$without('percentage')];
        yield 'percentage below 0' => [array_merge($campaign, ['percentage' => -1])];
        yield 'percentage above 100' => [array_merge($campaign, ['percentage' => 100.5])];
        yield 'percentage a string' => [array_merge($campaign, ['percentage' => '50'])];
        yield 'surveyUrl missing' => [$without('surveyUrl')];
        yield 'surveyUrl over http' => [array_merge($campaign, ['surveyUrl' => 'http://example-survey-tool.com/s/abc'])];
        yield 'surveyUrl javascript' => [array_merge($campaign, ['surveyUrl' => 'javascript:alert(1)//https://'])];
        yield 'surveyUrl without host' => [array_merge($campaign, ['surveyUrl' => 'https://'])];
        yield 'surveyUrl protocol relative' => [array_merge($campaign, ['surveyUrl' => '//example-survey-tool.com/s/abc'])];
        yield 'not an object' => ['campaign'];
        yield 'a list' => [['a', 'b']];
    }

    public function testParseAcceptsTheBoundariesOfPercentage(): void
    {
        $parsed = $this->parser->parse((string) json_encode([
            'campaigns' => [
                self::campaign(['id' => 'none', 'percentage' => 0]),
                self::campaign(['id' => 'all', 'percentage' => 100]),
                self::campaign(['id' => 'fraction', 'percentage' => 12.5]),
            ],
        ]));

        $this->assertSame(['none', 'all', 'fraction'], array_column($parsed['campaigns'], 'id'));
    }

    private static function campaign(array $overrides = []): array
    {
        return array_merge([
            'id' => 'pp-2027-q1',
            'priority' => 1,
            'enabled' => true,
            'endDate' => '2027-03-31',
            'bannerText' => 'Help us improve premium plugins',
            'ctaText' => '',
            'surveyUrl' => 'https://example-survey-tool.com/s/abc',
            'userTypes' => ['superuser'],
            'instanceTypes' => ['onpremise'],
            'plugins' => ['active' => [], 'inactive' => [], 'noPremiumPlugins' => false],
            'metrics' => [],
            'percentage' => 30,
        ], $overrides);
    }
}
