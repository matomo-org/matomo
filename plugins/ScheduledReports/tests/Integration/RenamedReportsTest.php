<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\ScheduledReports\tests\Integration;

use Piwik\Common;
use Piwik\Db;
use Piwik\Plugin\Manager;
use Piwik\Plugins\Goals\API as GoalsApi;
use Piwik\Plugins\MobileMessaging\MobileMessaging;
use Piwik\Plugins\ScheduledReports\API as APIScheduledReports;
use Piwik\Plugins\ScheduledReports\ScheduledReports;
use Piwik\Plugins\SitesManager\API as SitesManagerApi;
use Piwik\ReportRenderer;
use Piwik\Scheduler\Schedule\Schedule;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group Plugins
 * @group ScheduledReportsTest
 * @group RenamedReportsTest
 */
class RenamedReportsTest extends IntegrationTestCase
{
    private const RETIRED_GOALS_GET = 'Goals_get_idGoal--0';

    /**
     * @var int
     */
    private $idSite;

    /**
     * @var int
     */
    private $idGoal;

    public function setUp(): void
    {
        parent::setUp();

        FakeAccess::$superUser = true;

        Manager::getInstance()->loadPlugins([
            'API',
            'ScheduledReports',
            'MobileMessaging',
            'VisitsSummary',
            'Goals',
            'Ecommerce',
            'SegmentEditor',
        ]);
        Manager::getInstance()->installLoadedPlugins();

        $this->idSite = Fixture::createWebsite('2015-01-01 00:00:00');

        $this->idGoal = (int) GoalsApi::getInstance()->addGoal($this->idSite, 'Thank you page', 'url', 'thank-you', 'contains');

        APIScheduledReports::$cache = [];
    }

    public function testSavingAReportWithARetiredIdPersistsTheAllGoalsReport(): void
    {
        $idReport = $this->addReport(['VisitsSummary_get', self::RETIRED_GOALS_GET]);

        self::assertSame(
            ['VisitsSummary_get', 'Goals_get'],
            $this->getStoredReportsFromDb($idReport)
        );
    }

    public function testSavingAReportWithBothIdsPersistsASingleEntry(): void
    {
        $idReport = $this->addReport(['Goals_get', self::RETIRED_GOALS_GET]);

        self::assertSame(['Goals_get'], $this->getStoredReportsFromDb($idReport));
    }

    public function testSavingAReportWithARetiredIdPersistsTheEcommerceOrderReportWhereEcommerceIsOn(): void
    {
        $idSiteWithEcommerce = Fixture::createWebsite('2015-01-01 00:00:00', $ecommerce = 1);
        GoalsApi::getInstance()->addGoal($idSiteWithEcommerce, 'Thank you page', 'url', 'thank-you', 'contains');

        $idReport = $this->addReport([self::RETIRED_GOALS_GET], $idSiteWithEcommerce);

        self::assertSame(['Goals_get_idGoal--ecommerceOrder'], $this->getStoredReportsFromDb($idReport));
    }

    public function testSavingAReportWithAnUnknownIdIsStillRejected(): void
    {
        self::expectException(\Exception::class);
        self::expectExceptionMessage("Report Goals_get_idGoal--999 is unknown or not available for report type 'email'.");

        $this->addReport(['Goals_get_idGoal--999']);
    }

    public function testRejectingARetiredIdNamesTheRequestedId(): void
    {
        self::expectException(\Exception::class);
        self::expectExceptionMessage("Report Goals_get_idGoal--0 is unknown or not available for report type 'mobile'.");

        APIScheduledReports::getInstance()->addReport(
            $this->idSite,
            'Test report',
            Schedule::PERIOD_DAY,
            0,
            MobileMessaging::MOBILE_TYPE,
            MobileMessaging::SMS_FORMAT,
            [self::RETIRED_GOALS_GET],
            [MobileMessaging::PHONE_NUMBERS_PARAMETER => []]
        );
    }

    public function testUpdatingAReportThatStillReferencesADeletedGoalKeepsTheStoredId(): void
    {
        $deletedGoalReport = 'Goals_get_idGoal--' . $this->idGoal;
        $idReport = $this->addReport(['VisitsSummary_get', $deletedGoalReport]);

        $this->deleteGoal();

        $this->updateReport($idReport, ['VisitsSummary_get', $deletedGoalReport, 'Goals_get']);

        self::assertSame(['VisitsSummary_get', $deletedGoalReport, 'Goals_get'], $this->getStoredReportsFromDb($idReport));
    }

    public function testUpdatingAReportWhileEcommerceIsOffKeepsTheStoredEcommerceReport(): void
    {
        $idSiteWithEcommerce = Fixture::createWebsite('2015-01-01 00:00:00', $ecommerce = 1);
        $idReport = $this->addReport(['VisitsSummary_get', 'Goals_getItemsSku'], $idSiteWithEcommerce);

        SitesManagerApi::getInstance()->updateSite($idSiteWithEcommerce, null, null, $ecommerce = 0);
        APIScheduledReports::$cache = [];

        $this->updateReport($idReport, ['VisitsSummary_get', 'Goals_getItemsSku'], $idSiteWithEcommerce);

        self::assertSame(['VisitsSummary_get', 'Goals_getItemsSku'], $this->getStoredReportsFromDb($idReport));
    }

    public function testUpdatingAReportWithANewlyAddedUnknownIdIsStillRejected(): void
    {
        $idReport = $this->addReport(['VisitsSummary_get']);

        self::expectException(\Exception::class);
        self::expectExceptionMessage("Report Goals_get_idGoal--999 is unknown or not available for report type 'email'.");

        $this->updateReport($idReport, ['VisitsSummary_get', 'Goals_get_idGoal--999']);
    }

    public function testUpdatingAReportToAnotherTypeStillRejectsStoredIdsThatTypeDoesNotSupport(): void
    {
        $idReport = $this->addReport(['VisitsSummary_get']);

        self::expectException(\Exception::class);
        self::expectExceptionMessage("Report VisitsSummary_get is unknown or not available for report type 'mobile'.");

        APIScheduledReports::getInstance()->updateReport(
            $idReport,
            $this->idSite,
            'Test report',
            Schedule::PERIOD_DAY,
            0,
            MobileMessaging::MOBILE_TYPE,
            MobileMessaging::SMS_FORMAT,
            ['VisitsSummary_get'],
            [MobileMessaging::PHONE_NUMBERS_PARAMETER => []]
        );
    }

    private function deleteGoal(): void
    {
        GoalsApi::getInstance()->deleteGoal($this->idSite, $this->idGoal);
        APIScheduledReports::$cache = [];
    }

    /**
     * @param list<string> $reports
     */
    private function updateReport(int $idReport, array $reports, ?int $idSite = null): void
    {
        APIScheduledReports::getInstance()->updateReport(
            $idReport,
            $idSite ?? $this->idSite,
            'Test report',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            $reports,
            [
                ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY,
                ScheduledReports::ENFORCE_ORDER_PARAMETER => false,
            ]
        );
    }

    /**
     * @param list<string> $reports
     */
    private function addReport(array $reports, ?int $idSite = null): int
    {
        return APIScheduledReports::getInstance()->addReport(
            $idSite ?? $this->idSite,
            'Test report',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            $reports,
            [
                ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY,
                ScheduledReports::ENFORCE_ORDER_PARAMETER => false,
            ]
        );
    }

    /**
     * @return list<string>
     */
    private function getStoredReportsFromDb(int $idReport): array
    {
        $reports = Db::fetchOne(
            'SELECT reports FROM ' . Common::prefixTable('report') . ' WHERE idreport = ?',
            [$idReport]
        );

        return json_decode($reports, true);
    }

    public function provideContainerConfig()
    {
        return [
            'Piwik\Access' => new FakeAccess(),
        ];
    }
}
