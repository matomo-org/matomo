<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\System;

use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\DataAccess\ArchiveTableCreator;
use Piwik\Db;
use Piwik\DI;
use Piwik\Plugins\Feedback\Survey\CampaignSelector;
use Piwik\Plugins\Feedback\tests\Fixtures\SurveyCampaignMetricsFixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\ConsoleCommandTestCase;

/**
 * From the refresh command to the selection: the fetched list is stored, its metric rules are
 * evaluated against the archived data, and a page load selects with the stored results.
 *
 * @group Feedback
 * @group Survey
 */
class SurveyCampaignEligibilityTest extends ConsoleCommandTestCase
{
    /**
     * @var SurveyCampaignMetricsFixture
     */
    public static $fixture = null;

    private static int $outboundRequests = 0;

    private static string $response = '';

    /**
     * @var array<string, mixed>
     */
    private array $originalGeneral;

    public function setUp(): void
    {
        parent::setUp();

        $this->originalGeneral = Config::getInstance()->General;
        $general = $this->originalGeneral;
        $general['enable_internet_features'] = 1;
        Config::getInstance()->General = $general;

        self::$outboundRequests = 0;
        self::$response = '';
    }

    public function tearDown(): void
    {
        Config::getInstance()->General = $this->originalGeneral;

        parent::tearDown();
    }

    public function testTheRefreshEvaluatesTheMetricsThatTheSelectionThenUses(): void
    {
        $this->respondWithCampaigns([
            $this->campaign('no-metrics', '2099-12-31', []),
            $this->campaign('visits-reached', '2099-06-30', [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 5)]),
            $this->campaign('visits-not-reached', '2099-06-30', [$this->rule('nb_visits', 'day', '2026-11-02,2026-11-03', 6)]),
            $this->campaign('page-views-in-week', '2099-01-31', [$this->rule('nb_pageviews', 'week', '2026-11-02', 8)]),
            $this->campaign('not-archived', '2099-01-31', [$this->rule('nb_visits', 'month', '2026-09-01', 0)]),
            $this->campaign('not-additive', '2099-01-31', [$this->rule('nb_uniq_visitors', 'day', '2026-11-02', 0)]),
            $this->campaign('unknown-key', '2099-01-31', [$this->rule('nb_visits', 'day', '2026-11-02', 0) + ['max' => 10]]),
        ]);
        $archiveRows = $this->countArchiveRows();

        $this->assertSame(0, $this->runRefreshCommand(), $this->getCommandDisplayOutputErrorMessage());

        $this->assertSame(1, self::$outboundRequests);
        $this->assertSame($archiveRows, $this->countArchiveRows());

        FakeAccess::clearAccess(true);
        $this->assertSame(['page-views-in-week', 'visits-reached', 'no-metrics'], $this->getSelectedIds(1));

        FakeAccess::clearAccess(false, [1], [], 'admin');
        $this->assertSame([], $this->getSelectedIds(1));
        $this->assertSame(1, self::$outboundRequests);
    }

    public function testAnEmptyResponseLeavesNothingToSelect(): void
    {
        $this->respondWithCampaigns([]);

        $this->assertSame(0, $this->runRefreshCommand(), $this->getCommandDisplayOutputErrorMessage());

        FakeAccess::clearAccess(true);
        $this->assertSame([], $this->getSelectedIds(1));
    }

    public static function provideContainerConfigBeforeClass()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
            // the console boots its own event observers, so a listener added by the test would not hear the command's request
            'observers.global' => DI::add([
                ['Http.sendHttpRequest', DI::value(function ($url, $params, &$response, &$status) {
                    self::$outboundRequests++;
                    $response = self::$response;
                    $status = 200;
                })],
            ]),
        ];
    }

    private function runRefreshCommand(): int
    {
        return $this->applicationTester->run(['command' => 'feedback:refresh-survey-campaigns']);
    }

    /**
     * @return string[]
     */
    private function getSelectedIds(?int $idSite): array
    {
        $selector = StaticContainer::getContainer()->make(CampaignSelector::class);

        return array_column($selector->getEligibleCampaigns($idSite), 'id');
    }

    /**
     * @param list<array<string, mixed>> $campaigns
     */
    private function respondWithCampaigns(array $campaigns): void
    {
        self::$response = (string) json_encode(['campaigns' => $campaigns, 'invitationIntervalMonths' => 12]);
    }

    /**
     * @param list<array<string, mixed>> $metrics
     * @return array<string, mixed>
     */
    private function campaign(string $id, string $endDate, array $metrics): array
    {
        $campaign = [
            'id' => $id,
            'enabled' => true,
            'endDate' => $endDate,
            'surveyUrl' => 'https://example-survey-tool.com/s/' . $id,
            'percentage' => 100,
            'userTypes' => ['superuser'],
        ];
        if ([] !== $metrics) {
            $campaign['metrics'] = $metrics;
        }

        return $campaign;
    }

    /**
     * @param int|float $min
     * @return array<string, mixed>
     */
    private function rule(string $metric, string $period, string $date, $min): array
    {
        return ['metric' => $metric, 'period' => $period, 'date' => $date, 'min' => $min];
    }

    /**
     * @return array<string, int>
     */
    private function countArchiveRows(): array
    {
        $counts = [];
        foreach (ArchiveTableCreator::getTablesArchivesInstalled() as $table) {
            $counts[$table] = (int) Db::fetchOne('SELECT COUNT(*) FROM ' . $table);
        }

        return $counts;
    }
}

SurveyCampaignEligibilityTest::$fixture = new SurveyCampaignMetricsFixture();
