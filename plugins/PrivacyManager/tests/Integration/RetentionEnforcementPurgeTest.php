<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\PrivacyManager\tests\Integration;

use Piwik\Archive\ArchiveInvalidator;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Config;
use Piwik\Date;
use Piwik\Db;
use Piwik\Option;
use Piwik\Piwik;
use Piwik\Plugins\PrivacyManager\API;
use Piwik\Plugins\PrivacyManager\PrivacyManager;
use Piwik\Plugins\PrivacyManager\Settings\ReportRetention;
use Piwik\Policy\CnilPolicy;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tests\Framework\TestDataHelper\LogHelper;
use Piwik\Tracker\Cache as TrackerCache;
use Piwik\Tracker\Request;
use Piwik\Exception\InvalidRequestParameterException;

/**
 * Raw data deletion must apply the retention period a website is assessed against, so a website
 * enforcing a retention policy on its own is purged with that shorter period, while every other
 * website keeps the period configured for all websites.
 *
 * @group PrivacyManager
 * @group Plugins
 */
class RetentionEnforcementPurgeTest extends IntegrationTestCase
{
    /**
     * Age in days of the visits inserted for each website, around the retention periods tested.
     */
    private const VISIT_AGES = [100, 200, 500, 758, 759, 760, 800, 1100];

    /**
     * @var int
     */
    private $idSiteA;

    /**
     * @var int
     */
    private $idSiteB;

    /**
     * @var int
     */
    private $idSiteC;

    public function setUp(): void
    {
        parent::setUp();

        Fixture::createSuperUser();
        $this->idSiteA = Fixture::createWebsite('2020-01-01 00:00:00');
        $this->idSiteB = Fixture::createWebsite('2020-01-01 00:00:00');
        $this->idSiteC = Fixture::createWebsite('2020-01-01 00:00:00');

        $logHelper = new LogHelper();
        foreach ([$this->idSiteA, $this->idSiteB, $this->idSiteC] as $idSite) {
            foreach (self::VISIT_AGES as $age) {
                // midday, so no visit sits on the midnight boundary a retention period purges from
                $time = Date::factory('today')->subDay($age)->addHour(12)->getDatetime();
                $visit = $logHelper->insertVisit([
                    'idsite' => $idSite,
                    'visit_last_action_time' => $time,
                    'visit_first_action_time' => $time,
                ]);
                $logHelper->insertVisitAction($visit['idvisit'], ['idsite' => $idSite, 'server_time' => $time]);
            }
        }

        // the scheduled task skips its very first run and then runs once per interval
        Option::set(PrivacyManager::OPTION_LAST_DELETE_PIWIK_LOGS_INITIAL, 1);
        Option::set(PrivacyManager::OPTION_LAST_DELETE_PIWIK_LOGS, Date::factory('today')->subDay(8)->getTimestamp());
    }

    /**
     * @dataProvider getScheduledPurgeScenarios
     *
     * @param array{instance?: bool, siteA?: bool, siteC?: bool, cnilSiteA?: bool} $enforcement
     * @param int[] $expectedAgesA
     * @param int[] $expectedAgesB
     * @param int[] $expectedAgesC
     */
    public function testScheduledPurgeAppliesTheRetentionEachWebsiteIsAssessedAgainst(
        int $globalRetention,
        array $enforcement,
        array $expectedAgesA,
        array $expectedAgesB,
        array $expectedAgesC
    ): void {
        $this->saveDeleteLogsSettings(1, $globalRetention);
        $this->applyEnforcement($enforcement);

        $this->assertTrue((new PrivacyManager())->deleteLogData());

        $this->assertSame($expectedAgesA, $this->getRemainingVisitAges($this->idSiteA), 'website A');
        $this->assertSame($expectedAgesB, $this->getRemainingVisitAges($this->idSiteB), 'website B');
        $this->assertSame($expectedAgesC, $this->getRemainingVisitAges($this->idSiteC), 'website C');

        foreach ([$this->idSiteA, $this->idSiteB, $this->idSiteC] as $idSite) {
            // what is deleted is exactly what the compliance assessment of the website says is no longer kept
            $assessedRetention = ReportRetention::getInstance($idSite)->getValue();
            $keptAges = array_values(array_filter(self::VISIT_AGES, function ($age) use ($assessedRetention) {
                return $age <= $assessedRetention;
            }));
            $this->assertSame($keptAges, $this->getRemainingVisitAges($idSite), "assessed retention of website $idSite");

            // the actions of a deleted visit go with it
            $this->assertSame(count($keptAges), $this->getActionCount($idSite), "actions of website $idSite");
        }
    }

    public function getScheduledPurgeScenarios(): iterable
    {
        $keptFor1000Days = [100, 200, 500, 758, 759, 760, 800];
        $keptFor759Days = [100, 200, 500, 758, 759];

        yield 'nothing enforced keeps the retention of all websites' => [
            1000, [], $keptFor1000Days, $keptFor1000Days, $keptFor1000Days,
        ];

        yield 'one website enforcing retention is purged with its policy period alone' => [
            1000, ['siteA' => true], $keptFor759Days, $keptFor1000Days, $keptFor1000Days,
        ];

        yield 'every website enforcing retention is purged with its policy period' => [
            1000, ['siteA' => true, 'siteC' => true], $keptFor759Days, $keptFor1000Days, $keptFor759Days,
        ];

        yield 'a shorter retention is never increased by enforcement' => [
            180, ['siteA' => true], [100], [100], [100],
        ];

        yield 'a retention equal to the policy period needs no website specific purge' => [
            759, ['siteA' => true], $keptFor759Days, $keptFor759Days, $keptFor759Days,
        ];

        yield 'retention enforced for all websites applies to every website' => [
            1000, ['instance' => true], $keptFor759Days, $keptFor759Days, $keptFor759Days,
        ];

        yield 'a policy active for one website enforces its retention' => [
            1000, ['cnilSiteA' => true], $keptFor759Days, $keptFor1000Days, $keptFor1000Days,
        ];

        yield 'a website opting out of an active policy keeps the retention of all websites' => [
            1000, ['cnilSiteA' => true, 'siteA' => false], $keptFor1000Days, $keptFor1000Days, $keptFor1000Days,
        ];
    }

    public function testScheduledPurgeDeletesNothingWhenDeletionIsDisabledEvenIfAWebsiteEnforcesRetention(): void
    {
        $this->saveDeleteLogsSettings(0, 1000);
        $this->applyEnforcement(['siteA' => true]);

        $this->assertFalse((new PrivacyManager())->deleteLogData());

        $this->assertSame(self::VISIT_AGES, $this->getRemainingVisitAges($this->idSiteA));
        $this->assertSame(self::VISIT_AGES, $this->getRemainingVisitAges($this->idSiteB));
    }

    public function testScheduledPurgeUsesTheConfiguredRetentionWhenTheSettingsAreNotEditableAndNothingIsEnforced(): void
    {
        // the purge then reads config.ini.php, while the stored option is left over from before
        $config = Config::getInstance();
        $general = $config->General;
        $general['enable_delete_old_data_settings_admin'] = 0;
        $config->General = $general;
        $deleteLogs = $config->Deletelogs;
        $deleteLogs['delete_logs_enable'] = 1;
        $deleteLogs['delete_logs_older_than'] = 1000;
        $config->Deletelogs = $deleteLogs;
        Option::set('delete_logs_older_than', 180);

        $this->assertTrue((new PrivacyManager())->deleteLogData());

        $this->assertSame([100, 200, 500, 758, 759, 760, 800], $this->getRemainingVisitAges($this->idSiteA));
        $this->assertSame([100, 200, 500, 758, 759, 760, 800], $this->getRemainingVisitAges($this->idSiteB));
    }

    public function testPluginsAreAskedToDeleteTheirDataOnceWithTheRetentionOfAllWebsites(): void
    {
        $this->saveDeleteLogsSettings(1, 1000);
        $this->applyEnforcement(['siteA' => true]);

        $calls = [];
        Piwik::addAction('PrivacyManager.deleteLogsOlderThan', function (Date $dateUpperLimit, $deleteLogsOlderThan) use (&$calls) {
            $calls[] = [$dateUpperLimit->getDatetime(), $deleteLogsOlderThan];
        });

        $this->assertTrue((new PrivacyManager())->deleteLogData());

        $this->assertSame([[Date::factory('today')->subDay(1000)->getDatetime(), 1000]], $calls);
    }

    public function testManualPurgeAppliesTheRetentionOfAWebsiteEnforcingIt(): void
    {
        $this->saveDeleteLogsSettings(1, 1000);
        $this->applyEnforcement(['siteA' => true]);

        API::getInstance()->executeDataPurge(Fixture::ADMIN_USER_PASSWORD);

        $this->assertSame([100, 200, 500, 758, 759], $this->getRemainingVisitAges($this->idSiteA));
        $this->assertSame([100, 200, 500, 758, 759, 760, 800], $this->getRemainingVisitAges($this->idSiteB));
    }

    /**
     * @dataProvider getInvalidationScenarios
     *
     * @param array{instance?: bool, siteA?: bool, siteC?: bool, cnilSiteA?: bool} $enforcement
     * @param string[] $expectedProcessedDates
     * @param string[] $expectedWarningDates
     */
    public function testReportsAreOnlyInvalidatedForDaysTheWebsiteStillHasRawDataFor(
        int $ageInDays,
        array $enforcement,
        bool $expectInvalidatedA,
        bool $expectInvalidatedB,
        array $expectedProcessedDates,
        array $expectedWarningDates
    ): void {
        $this->saveDeleteLogsSettings(1, 1000);
        $this->applyEnforcement($enforcement);

        $day = Date::factory('today')->subDay($ageInDays);

        $result = StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated(
            [$this->idSiteA, $this->idSiteB],
            [$day],
            'day'
        );

        $placeholders = ['{day}', '{idSiteA}'];
        $values = [$day->toString(), $this->idSiteA];

        $this->assertSame($expectInvalidatedA, $this->hasInvalidation($this->idSiteA, $day), 'website A');
        $this->assertSame($expectInvalidatedB, $this->hasInvalidation($this->idSiteB, $day), 'website B');
        $this->assertSame(str_replace($placeholders, $values, $expectedProcessedDates), array_map('strval', $result->processedDates));
        $this->assertSame(str_replace($placeholders, $values, $expectedWarningDates), array_map('strval', $result->warningDates));
    }

    public function getInvalidationScenarios(): iterable
    {
        $lastDayWithLogsOfA = Date::factory('today')->subDay(759)->toString();
        $refusedForA = ["{day} (websites {idSiteA}: the last day with logs is $lastDayWithLogsOfA)"];

        // 800 days: raw data deleted for a website enforcing the 759 days, but kept for the others
        yield 'nothing enforced invalidates every website' => [800, [], true, true, ['{day}'], []];

        // the warning names the website, as the last day with logs reported for all websites does not apply to it
        yield 'a website enforcing retention refuses a day it has no raw data for' => [
            800, ['siteA' => true], false, true, ['{day}'], $refusedForA,
        ];

        yield 'a website enforcing retention refuses the first day it has no raw data for' => [
            760, ['siteA' => true], false, true, ['{day}'], $refusedForA,
        ];

        yield 'a website enforcing retention invalidates the last day it has raw data for' => [
            759, ['siteA' => true], true, true, ['{day}'], [],
        ];

        yield 'retention enforced for all websites refuses the day everywhere' => [800, ['instance' => true], false, false, [], ['{day}']];
    }

    public function testInvalidatingRecentDatesDoesNotLookUpWebsitesEnforcingRetention(): void
    {
        $this->saveDeleteLogsSettings(1, 1000);
        $this->applyEnforcement(['siteA' => true]);

        // archiving invalidates recent dates, which no retention policy reaches, so it must not pay for the lookup
        $this->assertEmpty($this->getPolicyStateQueriesWhileInvalidating(Date::factory('today')->subDay(500)));

        // a date a policy does reach needs it, which also shows the lookup is observed
        $this->assertNotEmpty($this->getPolicyStateQueriesWhileInvalidating(Date::factory('today')->subDay(800)));
    }

    /**
     * @return string[]
     */
    private function getPolicyStateQueriesWhileInvalidating(Date $day): array
    {
        $profiler = Db::get()->getProfiler();
        $profiler->setEnabled(true);
        $profiler->clear();

        try {
            StaticContainer::get(ArchiveInvalidator::class)->markArchivesAsInvalidated([$this->idSiteA, $this->idSiteB], [$day], 'day');
            $queries = array_map(function ($profile) {
                return $profile->getQuery();
            }, $profiler->getQueryProfiles() ?: []);
        } finally {
            $profiler->setEnabled(false);
        }

        return array_values(preg_grep('/site_setting.*setting_name LIKE/s', $queries));
    }

    /**
     * @dataProvider getCustomTimestampScenarios
     *
     * @param array{instance?: bool, siteA?: bool, cnilSiteA?: bool} $enforcement
     */
    public function testTrackingRequestsCannotAddRawDataOlderThanTheWebsiteKeeps(
        array $enforcement,
        bool $expectAcceptedA,
        bool $expectAcceptedB
    ): void {
        $this->saveDeleteLogsSettings(1, 1000);
        $this->applyEnforcement($enforcement);
        TrackerCache::deleteTrackerCache();

        $this->assertSame($expectAcceptedA, $this->isCustomTimestampAccepted($this->idSiteA, 800), 'website A');
        $this->assertSame($expectAcceptedB, $this->isCustomTimestampAccepted($this->idSiteB, 800), 'website B');
    }

    public function getCustomTimestampScenarios(): iterable
    {
        yield 'nothing enforced accepts the timestamp for every website' => [[], true, true];
        yield 'a website enforcing retention rejects a timestamp older than it keeps' => [['siteA' => true], false, true];
    }

    private function isCustomTimestampAccepted(int $idSite, int $daysAgo): bool
    {
        $cdt = Date::factory('today')->subDay($daysAgo)->getTimestamp();
        // an old custom timestamp needs an authenticated request
        $request = new class (['idsite' => $idSite, 'rec' => 1, 'cdt' => $cdt]) extends Request {
            protected $isAuthenticated = true;
        };

        try {
            return $cdt === $request->getCurrentTimestamp();
        } catch (InvalidRequestParameterException $e) {
            return false;
        }
    }

    private function hasInvalidation(int $idSite, Date $day): bool
    {
        return 0 < (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . Common::prefixTable('archive_invalidations') . ' WHERE idsite = ? AND date1 = ? AND period = 1',
            [$idSite, $day->toString()]
        );
    }

    private function saveDeleteLogsSettings(int $enabled, int $olderThan): void
    {
        PrivacyManager::savePurgeDataSettings([
            'delete_logs_enable' => $enabled,
            'delete_logs_older_than' => $olderThan,
            'delete_logs_schedule_lowest_interval' => 7,
        ]);
    }

    /**
     * @param array{instance?: bool, siteA?: bool, siteC?: bool, cnilSiteA?: bool} $enforcement
     */
    private function applyEnforcement(array $enforcement): void
    {
        if (isset($enforcement['cnilSiteA'])) {
            CnilPolicy::setActiveStatus($this->idSiteA, $enforcement['cnilSiteA']);
        }

        if (isset($enforcement['instance'])) {
            ReportRetention::setEnforced($enforcement['instance']);
        }

        if (isset($enforcement['siteA'])) {
            ReportRetention::setEnforced($enforcement['siteA'], $this->idSiteA);
        }

        if (isset($enforcement['siteC'])) {
            ReportRetention::setEnforced($enforcement['siteC'], $this->idSiteC);
        }
    }

    /**
     * @return int[]
     */
    private function getRemainingVisitAges(int $idSite): array
    {
        $rows = Db::fetchAll(
            'SELECT visit_last_action_time FROM ' . Common::prefixTable('log_visit') . ' WHERE idsite = ? ORDER BY visit_last_action_time DESC',
            [$idSite]
        );
        $times = array_column($rows, 'visit_last_action_time');

        $today = Date::factory('today');

        return array_map(function ($time) use ($today) {
            return (int) ceil(($today->getTimestamp() - Date::factory($time)->getTimestamp()) / 86400);
        }, $times);
    }

    private function getActionCount(int $idSite): int
    {
        return (int) Db::fetchOne(
            'SELECT COUNT(*) FROM ' . Common::prefixTable('log_link_visit_action') . ' WHERE idsite = ?',
            [$idSite]
        );
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
        ];
    }
}
