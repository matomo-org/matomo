<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\ScheduledReports\tests\Integration;

use Piwik\API\Proxy;
use Piwik\API\Request;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\DataTable;
use Piwik\Date;
use Piwik\Db;
use Piwik\Piwik;
use Piwik\Plugins\ScheduledReports\API as APIScheduledReports;
use Piwik\Plugins\ScheduledReports\GeneratedReport;
use Piwik\Plugins\ScheduledReports\ReportSchedule;
use Piwik\Plugins\ScheduledReports\ScheduledReports;
use Piwik\Plugins\ScheduledReports\Tasks;
use Piwik\Plugins\ScheduledReports\WidgetReportMapper;
use Piwik\Plugins\SegmentEditor\API as APISegmentEditor;
use Piwik\Plugins\SitesManager\API as APISitesManager;
use Piwik\Plugins\UsersManager\API as APIUsersManager;
use Piwik\Plugins\UsersManager\Model as UsersManagerModel;
use Piwik\Plugins\Dashboard\Model as DashboardModel;
use Piwik\Exception\InvalidRequestParameterException;
use Piwik\NoAccessException;
use Piwik\ReportRenderer;
use Piwik\Scheduler\Schedule\Schedule;
use Piwik\Scheduler\Task;
use Piwik\Site;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Widget\WidgetsList;
use Exception;
use ReflectionMethod;
use ReflectionProperty;

require_once PIWIK_INCLUDE_PATH . '/plugins/ScheduledReports/ScheduledReports.php';

/**
 * Class Plugins_ScheduledReportsTest
 *
 * @group Plugins
 * @group ScheduledReportsTest
 */
class ApiTest extends IntegrationTestCase
{
    private $idSite = 1;

    public function setUp(): void
    {
        parent::setUp();

        // setup the access layer
        self::setSuperUser();
        \Piwik\Plugin\Manager::getInstance()->loadPlugins(array('API', 'UserCountry', 'ScheduledReports',
            'MobileMessaging', 'VisitsSummary', 'Referrers', 'Dashboard', 'Live', 'SegmentEditor'));
        \Piwik\Plugin\Manager::getInstance()->installLoadedPlugins();

        APISitesManager::getInstance()->addSite("Test", array("http://piwik.net"));

        APISitesManager::getInstance()->addSite("Test", array("http://piwik.net"));
        FakeAccess::setIdSitesView(array($this->idSite, 2));
        APIScheduledReports::$cache = array();
    }

    public function testSendReportOverridesParametersCorrectly()
    {
        $reportIds = [
            'UserCountry_getCity',
            'DevicesDetection_getType',
        ];

        Piwik::addAction(APIScheduledReports::GET_REPORT_TYPES_EVENT, function (&$reportTypes) {
            $reportTypes['dummyreporttype'] = 'dummyreporttype.png';
        });

        Piwik::addAction(APIScheduledReports::GET_REPORT_FORMATS_EVENT, function (&$reportFormats) {
            $reportFormats['dummyreportformat'] = 'dummyreportformat.png';
        });

        Piwik::addAction(APIScheduledReports::GET_REPORT_METADATA_EVENT, function (&$availableReportData, $reportType, $idSite) {
            if ($reportType == 'dummyreporttype') {
                $availableReportData = \Piwik\Plugins\API\API::getInstance()->getReportMetadata($idSite);
            }
        });

        Piwik::addAction(APIScheduledReports::GET_RENDERER_INSTANCE_EVENT, function (&$reportRenderer, $reportType, $outputType, $report) {
            if ($reportType == 'dummyrepor') { // apparently this gets cut off
                $reportRenderer = new class () extends ReportRenderer {
                    public function setLocale($locale)
                    {
                    }
                    public function sendToDisk($filename)
                    {
                        $path = PIWIK_INCLUDE_PATH . '/tmp/' . $filename;
                        file_put_contents($path, 'dummyreportdata');
                        return $path;
                    }
                    public function sendToBrowserDownload($filename)
                    {
                    }
                    public function sendToBrowserInline($filename)
                    {
                    }
                    public function getRenderedReport()
                    {
                    }
                    public function renderFrontPage($reportTitle, $prettyDate, $description, $reportMetadata, $segment)
                    {
                    }
                    public function renderReport($processedReport)
                    {
                    }
                    public function getAttachments($report, $processedReports, $prettyDate)
                    {
                        return [];
                    }
                };
            }
        });

        $idReport = APIScheduledReports::getInstance()->addReport(
            $this->idSite,
            'send report',
            'never',
            6,
            'dummyreporttype',
            'dummyreportformat',
            $reportIds,
            [ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY]
        );

        $eventCalledWith = [];
        Piwik::addAction(APIScheduledReports::SEND_REPORT_EVENT, function (
            &$reportType,
            $report,
            $contents,
            $filename,
            $prettyDate,
            $reportSubject,
            $reportTitle,
            $additionalFiles,
            $period,
            $force
        ) {
            $eventCalledWith[] = [$reportType, $report, $contents, $filename, $prettyDate, $reportSubject, $reportTitle, $additionalFiles,
                $period->getLabel() . ' ' . $period->getRangeString(), $force];
        });

        Request::processRequest('ScheduledReports.sendReport', [
            'idReport' => $idReport,
            'period' => 'year',
            'date' => '2018-02-04',
        ]);

        $expectedEventArgs = [];
        $this->assertEquals($expectedEventArgs, $eventCalledWith);
    }

    public function testGetWidgetReportMapIncludesUnmappedWidgets()
    {
        $mapper = new WidgetReportMapper();
        $widgetReportMapping = $mapper->getMappingForSite($this->idSite);
        $unmappedWidgetId = null;
        $unmappedWidgetName = null;
        foreach (WidgetsList::get()->getWidgetConfigs() as $widgetConfig) {
            $uniqueId = $widgetConfig->getUniqueId();
            if (isset($widgetReportMapping[$uniqueId])) {
                continue;
            }
            if (in_array($uniqueId, WidgetReportMapper::NO_REPORT_WIDGETS, true)) {
                continue;
            }
            $unmappedWidgetId = $uniqueId;
            $widgetNamesById = $mapper->getWidgetNamesById([$uniqueId]);
            $unmappedWidgetName = $widgetNamesById[$uniqueId] ?? null;
            break;
        }

        $this->assertNotEmpty($unmappedWidgetId);
        $this->assertNotEmpty($unmappedWidgetName);

        $layout = json_encode([
            [
                [
                    'uniqueId' => WidgetsList::getWidgetUniqueId('VisitsSummary', 'get'),
                    'parameters' => [
                        'module' => 'VisitsSummary',
                        'action' => 'get',
                    ],
                ],
            ],
            [
                [
                    'uniqueId' => $unmappedWidgetId,
                ],
            ],
        ]);

        $dashboardModel = new DashboardModel();
        $dashboardModel->updateLayoutForUser(Piwik::getCurrentUserLogin(), 1, $layout);

        $result = APIScheduledReports::getInstance()->getWidgetReportMap(1, $this->idSite);

        $this->assertArrayHasKey('dashboardName', $result);
        $this->assertArrayHasKey('email', $result);
        $this->assertArrayHasKey('unmappedWidgets', $result);
        $this->assertArrayHasKey('VisitsSummary_get', $result['email']);
        $this->assertNotEmpty($result['unmappedWidgets']);

        $this->assertContains($unmappedWidgetName, $result['unmappedWidgets']);
        $this->assertSame(Piwik::translate('Dashboard_DashboardOf', Piwik::getCurrentUserLogin()), $result['dashboardName']);
    }

    public function testGetWidgetReportMapReturnsEmptyWhenLayoutIsEmpty()
    {
        $dashboardModel = new DashboardModel();
        $dashboardModel->updateLayoutForUser(Piwik::getCurrentUserLogin(), 1, '[]');

        $result = APIScheduledReports::getInstance()->getWidgetReportMap(1, $this->idSite);

        $this->assertSame([], $result['email']);
        $this->assertSame([], $result['unmappedWidgets']);
        $this->assertSame(Piwik::translate('Dashboard_DashboardOf', Piwik::getCurrentUserLogin()), $result['dashboardName']);
    }

    public function testGetWidgetReportMapUsesDefaultDashboardWhenDashboardOneIsMissing()
    {
        $dashboardModel = new DashboardModel();
        $dashboardModel->deleteAllLayoutsForUser(Piwik::getCurrentUserLogin());

        $result = APIScheduledReports::getInstance()->getWidgetReportMap(1, $this->idSite);

        $this->assertNotEmpty($result['email']);
        $this->assertSame(
            ['General_Visitors' . ' ' . 'Live_VisitorsInRealTime', 'General_Visitors' . ' ' . 'VisitsSummary_WidgetVisits'],
            $result['unmappedWidgets']
        );
        $this->assertSame('Dashboard_Dashboard', $result['dashboardName']);
    }

    public function testGetWidgetReportMapIncludesIdSegmentWhenSegmentMatchesSavedSegment()
    {
        $this->createSimpleDashboardLayout();
        $segmentDefinition = 'visitIp==127.0.0.1';
        $idSegment = APISegmentEditor::getInstance()->add('firefox-segment', $segmentDefinition, $this->idSite);

        $result = APIScheduledReports::getInstance()->getWidgetReportMap(1, $this->idSite, $segmentDefinition);

        $this->assertArrayHasKey('idSegment', $result);
        $this->assertSame($idSegment, $result['idSegment']);
    }

    public function testGetWidgetReportMapReturnsNullIdSegmentWhenNoMatch()
    {
        $this->createSimpleDashboardLayout();
        APISegmentEditor::getInstance()->add('localhost-segment', 'visitIp==127.0.0.1', $this->idSite);

        $result = APIScheduledReports::getInstance()->getWidgetReportMap(1, $this->idSite, 'visitIp==127.0.0.2');

        $this->assertArrayHasKey('idSegment', $result);
        $this->assertNull($result['idSegment']);
    }

    public function testGetWidgetReportMapAcceptsEncodedSegmentEquivalent()
    {
        $this->createSimpleDashboardLayout();
        $segmentDefinition = 'visitIp==127.0.0.1;visitIp!=127.0.0.2';
        $idSegment = APISegmentEditor::getInstance()->add('localhost-complex-segment', $segmentDefinition, $this->idSite);

        $result = APIScheduledReports::getInstance()->getWidgetReportMap(1, $this->idSite, urlencode($segmentDefinition));

        $this->assertArrayHasKey('idSegment', $result);
        $this->assertSame($idSegment, $result['idSegment']);
    }

    public function testGetWidgetReportMapWithEmptySegmentKeepsNullIdSegment()
    {
        $this->createSimpleDashboardLayout();
        APISegmentEditor::getInstance()->add('localhost-segment', 'visitIp==127.0.0.1', $this->idSite);

        $result = APIScheduledReports::getInstance()->getWidgetReportMap(1, $this->idSite, '');

        $this->assertArrayHasKey('idSegment', $result);
        $this->assertNull($result['idSegment']);
    }

    public function testGetWidgetReportMapReturnsEmptyWhenDashboardIsMissing()
    {
        $result = APIScheduledReports::getInstance()->getWidgetReportMap(999, $this->idSite);

        $this->assertSame([], $result['email']);
        $this->assertSame([], $result['unmappedWidgets']);
        $this->assertSame('', $result['dashboardName']);
    }

    public function testGetWidgetReportMapThrowsWhenAnonymous()
    {
        $this->setAnonymous();

        $this->expectException(NoAccessException::class);

        APIScheduledReports::getInstance()->getWidgetReportMap(1, $this->idSite);
    }

    public function testGetWidgetReportMapThrowsWhenDashIdHasInvalidType()
    {
        $this->expectException(\TypeError::class);

        APIScheduledReports::getInstance()->getWidgetReportMap(array('1'), $this->idSite);
    }

    public function testGetWidgetReportMapThrowsWhenIdSiteIsInvalid()
    {
        $this->expectException(\TypeError::class);

        APIScheduledReports::getInstance()->getWidgetReportMap(1, 'abc');
    }

    public function testGetWidgetReportMapThrowsWhenSegmentHasInvalidType()
    {
        $this->expectException(\TypeError::class);

        APIScheduledReports::getInstance()->getWidgetReportMap(1, $this->idSite, array('foo'));
    }

    public function testGetWidgetReportMapThrowsWhenDashIdIsNotPositive()
    {
        $this->expectException(InvalidRequestParameterException::class);

        APIScheduledReports::getInstance()->getWidgetReportMap(0, $this->idSite);
    }

    public function testGetWidgetReportMapThrowsWhenIdSiteIsNotPositive()
    {
        $this->expectException(InvalidRequestParameterException::class);

        APIScheduledReports::getInstance()->getWidgetReportMap(1, 0);
    }

    private function createSimpleDashboardLayout(): void
    {
        $layout = json_encode([
            [
                [
                    'uniqueId' => WidgetsList::getWidgetUniqueId('VisitsSummary', 'get'),
                    'parameters' => [
                        'module' => 'VisitsSummary',
                        'action' => 'get',
                    ],
                ],
            ],
        ]);

        $dashboardModel = new DashboardModel();
        $dashboardModel->updateLayoutForUser(Piwik::getCurrentUserLogin(), 1, $layout);
    }

    /**
     * @group Plugins
     */
    public function testAddReportGetReports()
    {
        $data = array(
            'idsite'      => $this->idSite,
            'description' => 'test description"',
            'type'        => 'email',
            'period'      => Schedule::PERIOD_DAY,
            'period_param' => 'month',
            'hour'        => '4',
            'format'      => 'pdf',
            'reports'     => array('UserCountry_getCountry'),
            'parameters'  => array(
                'displayFormat'    => '1',
                'emailMe'          => true,
                'additionalEmails' => array('test@test.com', 't2@test.com'),
                'evolutionGraph'   => true,
                'enforceOrder'     => true,
            ),
        );

        $dataWebsiteTwo = $data;
        $dataWebsiteTwo['idsite'] = 2;
        $dataWebsiteTwo['period'] = Schedule::PERIOD_MONTH;

        self::addReport($dataWebsiteTwo);

        // Testing getReports without parameters
        $tmp = APIScheduledReports::getInstance()->getReports();
        $report = reset($tmp);
        $this->assertReportsEqual($report, $dataWebsiteTwo);

        $idReport = self::addReport($data);

        // Passing 3 parameters
        $tmp = APIScheduledReports::getInstance()->getReports($this->idSite, $data['period'], $idReport);
        $report = reset($tmp);
        $this->assertReportsEqual($report, $data);

        // Passing only idsite
        $tmp = APIScheduledReports::getInstance()->getReports($this->idSite);
        $report = reset($tmp);
        $this->assertReportsEqual($report, $data);

        // Passing only period
        $tmp = APIScheduledReports::getInstance()->getReports($idSite = false, $data['period']);
        $report = reset($tmp);
        $this->assertReportsEqual($report, $data);

        // Passing only idreport
        $tmp = APIScheduledReports::getInstance()->getReports($idSite = false, $period = false, $idReport);
        $report = reset($tmp);
        $this->assertReportsEqual($report, $data);
    }

    public function testAddReportNormalisesSegmentIdToInteger()
    {
        $idSegment = APISegmentEditor::getInstance()->add('some-segment', 'visitServerHour>=0', $this->idSite);

        // a non-integer segment id must be stored as its integer value, never rounded to a different id
        $idReport = APIScheduledReports::getInstance()->addReport(
            $this->idSite,
            'segment normalisation',
            Schedule::PERIOD_DAY,
            '4',
            'email',
            'pdf',
            array('UserCountry_getCountry'),
            array('displayFormat' => '1', 'emailMe' => true, 'evolutionGraph' => false),
            $idSegment . '.9'
        );

        $reports = APIScheduledReports::getInstance()->getReports($this->idSite, false, $idReport);
        $report  = reset($reports);

        $this->assertSame($idSegment, (int) $report['idsegment']);
    }

    public function testGetReportsDoesNotReuseCachedResultForADifferentSegment()
    {
        $idSegmentOne = APISegmentEditor::getInstance()->add('segment one', 'visitServerHour>=0', $this->idSite);
        $idSegmentTwo = APISegmentEditor::getInstance()->add('segment two', 'visitServerHour>=1', $this->idSite);

        $idReportSegmentOne = $this->addReportWithSegment('report segment one', $idSegmentOne);
        $idReportSegmentTwo = $this->addReportWithSegment('report segment two', $idSegmentTwo);
        $idReportNoSegment = $this->addReportWithSegment('report without segment', false);

        // the static cache is intentionally not reset between these calls
        $api = APIScheduledReports::getInstance();
        $this->assertSame([$idReportSegmentOne], $this->getReportIds($api->getReports($this->idSite, false, false, false, $idSegmentOne)));
        $this->assertSame([$idReportSegmentTwo], $this->getReportIds($api->getReports($this->idSite, false, false, false, $idSegmentTwo)));

        $allReportIds = $this->getReportIds($api->getReports($this->idSite));
        sort($allReportIds);
        $this->assertSame([$idReportSegmentOne, $idReportSegmentTwo, $idReportNoSegment], $allReportIds);
    }

    public function testGetReportsDoesNotReuseCachedResultForAnInvalidSegmentValue()
    {
        $idSegment = APISegmentEditor::getInstance()->add('segment one', 'visitServerHour>=0', $this->idSite);

        $idReportSegment = $this->addReportWithSegment('report with segment', $idSegment);
        $idReportNoSegment = $this->addReportWithSegment('report without segment', false);

        // the static cache is intentionally not reset between these calls
        $api = APIScheduledReports::getInstance();
        $this->assertSame([], $api->getReports($this->idSite, false, false, false, 'abc'));
        $this->assertSame([], $api->getReports($this->idSite, false, false, false, $idSegment . '.5'));

        $this->assertSame([$idReportSegment], $this->getReportIds($api->getReports($this->idSite, false, false, false, $idSegment)));

        $allReportIds = $this->getReportIds($api->getReports($this->idSite));
        sort($allReportIds);
        $this->assertSame([$idReportSegment, $idReportNoSegment], $allReportIds);
    }

    public function testSegmentDeactivationIsNotBlockedByReportsOfAnotherSegmentLoadedEarlier()
    {
        $idSegmentUsed = APISegmentEditor::getInstance()->add('used segment', 'visitServerHour>=0', $this->idSite);
        $idSegmentUnused = APISegmentEditor::getInstance()->add('unused segment', 'visitServerHour>=1', $this->idSite);

        $this->addReportWithSegment('report using a segment', $idSegmentUsed);

        $scheduledReports = new ScheduledReports();

        $deactivationOfUsedSegmentThrew = false;
        try {
            $scheduledReports->segmentDeactivation($idSegmentUsed);
        } catch (Exception $e) {
            $deactivationOfUsedSegmentThrew = true;
        }
        $this->assertTrue($deactivationOfUsedSegmentThrew, 'Deactivating a segment used by a report should throw');

        // must not reuse the reports of the other segment loaded earlier in the same request
        $scheduledReports->segmentDeactivation($idSegmentUnused);
        $this->addToAssertionCount(1);
    }

    public function testGetReportsReturnsOnlyTheCurrentUsersReportsWhateverTheCallOrderInOneRequest()
    {
        $this->setSuperUserLogin();
        APIUsersManager::getInstance()->addUser('viewUser', 'password', 'viewuser@example.org');
        APIUsersManager::getInstance()->setUserAccess('viewUser', 'view', $this->idSite);

        $idReportSuperUser = $this->addReportWithSegment('super user report', false);

        $this->setViewUser('viewUser');
        $idReportViewUser = $this->addReportWithSegment('view user report', false);

        // the static cache is intentionally not reset between these calls
        $api = APIScheduledReports::getInstance();

        $this->setSuperUserLogin();
        $superUserReportIds = $this->getReportIds($api->getReports($this->idSite));
        $this->setViewUser('viewUser');
        $viewUserReportIds = $this->getReportIds($api->getReports($this->idSite));

        sort($superUserReportIds);
        $this->assertSame([$idReportSuperUser, $idReportViewUser], $superUserReportIds);
        $this->assertSame([$idReportViewUser], $viewUserReportIds);

        APIScheduledReports::$cache = [];

        $this->setViewUser('viewUser');
        $viewUserReportIds = $this->getReportIds($api->getReports($this->idSite));
        $this->setSuperUserLogin();
        $superUserReportIds = $this->getReportIds($api->getReports($this->idSite));

        sort($superUserReportIds);
        $this->assertSame([$idReportViewUser], $viewUserReportIds);
        $this->assertSame([$idReportSuperUser, $idReportViewUser], $superUserReportIds);
    }

    public function testGetReportsDoesNotReuseAnotherLoginsCachedResultWhenLoginAndPeriodContainDots()
    {
        $this->setSuperUserLogin();
        APIUsersManager::getInstance()->addUser('dotted', 'password', 'dotted@example.org');
        APIUsersManager::getInstance()->addUser('dotted.1', 'password', 'dotted1@example.org');

        FakeAccess::clearAccess(false, [], [2], 'dotted.1');
        $data = self::getDailyPDFReportData(2);
        self::addReport($data);

        // the static cache is intentionally not reset between these calls
        $this->assertCount(1, APIScheduledReports::getInstance()->getReports(2, Schedule::PERIOD_DAY));

        // a different login whose parameters, joined with dots, spell the same text must not get the result above
        FakeAccess::clearAccess(false, [], [$this->idSite], 'dotted');
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Period schedule must be one of the following');
        APIScheduledReports::getInstance()->getReports($this->idSite, '2.' . Schedule::PERIOD_DAY);
    }

    public function testGetReportsDoesNotReuseCachedResultForArgumentsTheQueryTreatsDifferently()
    {
        $this->setSuperUserLogin();
        APIUsersManager::getInstance()->addUser('viewUser', 'password', 'viewuser@example.org');
        APIUsersManager::getInstance()->setUserAccess('viewUser', 'view', $this->idSite);

        $idReportSuperUser = $this->addReportWithSegment('super user report', false);
        $this->setViewUser('viewUser');
        $idReportViewUser = $this->addReportWithSegment('view user report', false);
        $this->setSuperUserLogin();

        // the static cache is intentionally not reset between these calls; HTTP API parameters arrive as strings
        $api = APIScheduledReports::getInstance();

        $allReportIds = $this->getReportIds($api->getReports($this->idSite));
        sort($allReportIds);
        $this->assertSame([$idReportSuperUser, $idReportViewUser], $allReportIds);

        $this->assertSame([$idReportSuperUser], $this->getReportIds($api->getReports($this->idSite, false, false, 'true')));
        $this->assertSame([], $api->getReports('abc'));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Requested report couldn't be found.");
        $api->getReports($this->idSite, false, 'abc');
    }

    public function testAddReportRejectsNonNumericSegmentId()
    {
        // a non-numeric segment id must be rejected, not silently coerced to "no segment"
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid segment identifier');

        APIScheduledReports::getInstance()->addReport(
            $this->idSite,
            'invalid segment',
            Schedule::PERIOD_DAY,
            '4',
            'email',
            'pdf',
            array('UserCountry_getCountry'),
            array('displayFormat' => '1', 'emailMe' => true, 'evolutionGraph' => false),
            'not-a-number'
        );
    }

    public function testAddReportDefaultsEnforceOrderToFalse()
    {
        $data = self::getDailyPDFReportData($this->idSite);
        $idReport = self::addReport($data);

        $reports = APIScheduledReports::getInstance()->getReports($this->idSite, $data['period'], $idReport);
        $report = reset($reports);

        $this->assertArrayHasKey('enforceOrder', $report['parameters']);
        $this->assertFalse($report['parameters']['enforceOrder']);
    }

    /**
     * @group Plugins
     */
    public function testGetReportsIdReportNotFound()
    {
        $this->expectException(Exception::class);
        APIScheduledReports::getInstance()->getReports($idSite = false, $period = false, $idReport = 1);
    }

    /**
     * @group Plugins
     */
    public function testGetReportsInvalidPermission()
    {
        $this->expectException(Exception::class);
        APIScheduledReports::getInstance()->getReports(
            $idSite = 44,
            $period = false,
            self::addReport(self::getDailyPDFReportData($this->idSite))
        );
    }

    /**
     * @group Plugins
     */
    public function testAddReportInvalidWebsite()
    {
        $this->expectException(Exception::class);
        self::addReport(self::getDailyPDFReportData(33));
    }

    /**
     * @group Plugins
     */
    public function testAddReportInvalidPeriod()
    {
        $this->expectException(Exception::class);
        $data = self::getDailyPDFReportData($this->idSite);
        $data['period'] = 'dx';
        self::addReport($data);
    }

    /**
     * @group Plugins
     */
    public function testUpdateReport()
    {
        $idReport = self::addReport(self::getDailyPDFReportData($this->idSite));
        $dataAfter = self::getMonthlyEmailReportData($this->idSite);

        self::updateReport($idReport, $dataAfter);

        $reports = APIScheduledReports::getInstance()->getReports($idSite = false, $period = false, $idReport);

        $this->assertReportsEqual(
            reset($reports),
            $dataAfter
        );
    }

    /**
     * @group Plugins
     */
    public function testDeleteReport()
    {
        // Deletes non existing report throws exception
        try {
            APIScheduledReports::getInstance()->deleteReport($idReport = 1);
            $this->fail('Exception not raised');
        } catch (Exception $e) {
        }

        $idReport = self::addReport(self::getMonthlyEmailReportData($this->idSite));
        $this->assertEquals(1, count(APIScheduledReports::getInstance()->getReports()));
        APIScheduledReports::getInstance()->deleteReport($idReport);
        $this->assertEquals(0, count(APIScheduledReports::getInstance()->getReports()));
    }

    /**
     * @group Plugins
     */
    public function testGetScheduledTasks()
    {
        // stub API to control getReports() return values
        $report1 = self::getDailyPDFReportData($this->idSite);
        $report1['idreport'] = 1;
        $report1['hour'] = 0;
        $report1['deleted'] = 0;

        $report2 = self::getMonthlyEmailReportData($this->idSite);
        $report2['idreport'] = 2;
        $report2['idsite'] = 2;
        $report2['hour'] = 0;
        $report2['deleted'] = 0;

        $report3 = self::getMonthlyEmailReportData($this->idSite);
        $report3['idreport'] = 3;
        $report3['deleted'] = 1; // should not be scheduled

        $report4 = self::getMonthlyEmailReportData($this->idSite);
        $report4['idreport'] = 4;
        $report4['idsite'] = 1;
        $report4['hour'] = 8;
        $report4['deleted'] = 0;

        $report5 = self::getMonthlyEmailReportData($this->idSite);
        $report5['idreport'] = 5;
        $report5['idsite'] = 2;
        $report5['hour'] = 8;
        $report5['deleted'] = 0;

        // test no exception is raised when a scheduled report is set to never send
        $report6 = self::getMonthlyEmailReportData($this->idSite);
        $report6['idreport'] = 6;
        $report6['period'] = Schedule::PERIOD_NEVER;
        $report6['deleted'] = 0;

        // local Monday 05:00 in Asia/Shanghai is Sunday 21:00 UTC
        $report7 = self::getMonthlyEmailReportData($this->idSite);
        $report7['idreport'] = 7;
        $report7['idsite'] = 3;
        $report7['period'] = Schedule::PERIOD_WEEK;
        $report7['hour'] = 21;
        $report7['deleted'] = 0;

        $stubbedAPIScheduledReports = $this->getMockBuilder('\\Piwik\\Plugins\\ScheduledReports\\API')
                                           ->setMethods(array('getReports', 'getInstance'))
                                           ->disableOriginalConstructor()
                                           ->getMock();
        $stubbedAPIScheduledReports->expects($this->any())->method('getReports')->will($this->returnValue(
            array($report1, $report2, $report3, $report4, $report5, $report6, $report7)
        ));
        \Piwik\Plugins\ScheduledReports\API::setSingletonInstance($stubbedAPIScheduledReports);

        // initialize sites 1 and 2
        Site::setSites(array(
            1 => array('timezone' => 'Europe/Paris'),
            2 => array('timezone' => 'UTC-6.5'),
            3 => array('timezone' => 'Asia/Shanghai'),
        ));

        // expected tasks
        // NOTE: scheduled reports are always saved with UTC, to avoid daylight saving issues
        $scheduleTask1 = Schedule::factory('daily');
        $scheduleTask1->setHour(0);
        $scheduleTask1->setTimezone('UTC');

        // weekly and monthly reports are kept on the site's local Monday / first day of the month
        $scheduleTask2 = new ReportSchedule(Schedule::PERIOD_MONTH, 2);
        $scheduleTask2->setHour(0);

        $scheduleTask3 = new ReportSchedule(Schedule::PERIOD_MONTH, 1);
        $scheduleTask3->setHour(8);

        $scheduleTask4 = new ReportSchedule(Schedule::PERIOD_MONTH, 2);
        $scheduleTask4->setHour(8);

        $scheduleTask5 = new ReportSchedule(Schedule::PERIOD_WEEK, 3);
        $scheduleTask5->setHour(21);

        $expectedTasks = array(
            new Task(APIScheduledReports::getInstance(), 'sendReport', 1, $scheduleTask1),
            new Task(APIScheduledReports::getInstance(), 'sendReport', 2, $scheduleTask2),
            new Task(APIScheduledReports::getInstance(), 'sendReport', 4, $scheduleTask3),
            new Task(APIScheduledReports::getInstance(), 'sendReport', 5, $scheduleTask4),
            new Task(APIScheduledReports::getInstance(), 'sendReport', 7, $scheduleTask5),
        );

        $pdfReportPlugin = new Tasks();
        $pdfReportPlugin->schedule();
        $tasks = $pdfReportPlugin->getScheduledTasks();
        $this->assertEquals($expectedTasks, $tasks);

        // the scheduler computes the next run as super user
        self::setSuperUser();
        $localTime = Date::adjustForTimezone($tasks[4]->getRescheduledTime(), 'Asia/Shanghai');
        $this->assertSame('Monday 05:00', gmdate('l H:i', $localTime));

        \Piwik\Plugins\ScheduledReports\API::unsetInstance();
    }

    public function testAddingAUserRemovesReportsLeftBehindByAnEarlierAccountWithThatLogin()
    {
        self::setSuperUser();
        $this->addReportOwnedBy('recycledLogin');

        // delete the account, leaving its report in place
        $this->deleteUserRow('recycledLogin');
        $this->assertCount(1, $this->getReportsForLogin('recycledLogin'));

        APIUsersManager::getInstance()->addUser('recycledLogin', 'password', 'recycled2@example.org');

        $this->assertSame(array(), $this->getReportsForLogin('recycledLogin'));
    }

    public function testAddingAUserThroughTheModelRemovesReportsLeftBehindByAnEarlierAccountWithThatLogin()
    {
        self::setSuperUser();
        $this->addReportOwnedBy('recycledModelLogin');

        // delete the account, leaving its report in place
        $this->deleteUserRow('recycledModelLogin');
        $this->assertCount(1, $this->getReportsForLogin('recycledModelLogin'));

        // added through the model directly, the way just in time provisioning creates users
        (new UsersManagerModel())->addUser(
            'recycledModelLogin',
            'password',
            'recycledmodel@example.org',
            Date::now()->getDatetime()
        );

        $this->assertSame(array(), $this->getReportsForLogin('recycledModelLogin'));
    }

    private function addReportOwnedBy(string $login): void
    {
        APIUsersManager::getInstance()->addUser($login, 'password', $login . '@example.org');
        APIUsersManager::getInstance()->setUserAccess($login, 'view', $this->idSite);

        $originalIdentity = FakeAccess::$identity;
        FakeAccess::$identity = $login;

        try {
            self::addReport(self::getDailyPDFReportData($this->idSite));
        } finally {
            FakeAccess::$identity = $originalIdentity;
        }
    }

    private function deleteUserRow(string $login): void
    {
        Db::query('DELETE FROM ' . Common::prefixTable('user') . ' WHERE login = ?', array($login));
    }

    private function getReportsForLogin(string $login): array
    {
        return Db::fetchAll(
            'SELECT idreport FROM ' . Common::prefixTable('report') . ' WHERE login = ?',
            array($login)
        );
    }

    /**
     * Dataprovider for testGetReportSubjectAndReportTitle
     */
    public function getGetReportSubjectAndReportTitleTestCases()
    {
        return array(
            array('<Piwik.org>', '<Piwik.org>', '<Piwik.org>', array('DevicesDetection_getBrowserEngines')),
            array('Piwik.org', 'Piwik.org', 'Piwik.org', array('MultiSites_getAll', 'DevicesDetection_getBrowserEngines')),
            array('General_MultiSitesSummary', 'General_MultiSitesSummary', 'Piwik.org', array('MultiSites_getAll')),
        );
    }

    /**
     * @group Plugins
     *
     * @dataProvider getGetReportSubjectAndReportTitleTestCases
     */
    public function testGetReportSubjectAndReportTitle($expectedReportSubject, $expectedReportTitle, $websiteName, $reports)
    {
        $getReportSubjectAndReportTitle = new ReflectionMethod(
            '\\Piwik\\Plugins\\ScheduledReports\\API',
            'getReportSubjectAndReportTitle'
        );

        [$reportSubject, $reportTitle] = $getReportSubjectAndReportTitle->invoke(null, $websiteName, $reports);
        $this->assertEquals($expectedReportSubject, $reportSubject);
        $this->assertEquals($expectedReportTitle, $reportTitle);
    }

    public function testGenerateReportCatchesIndividualReportProcessExceptionsWithoutFailingToGenerateWholeReport()
    {
        $realProxy = new Proxy();

        $mockProxy = $this->getMockBuilder('Piwik\API\Proxy')->setMethods(array('call'))->getMock();
        $mockProxy->expects($this->any())->method('call')->willReturnCallback(function ($className, $methodName, $parametersRequest) use ($realProxy) {
            switch ($className) {
                case '\Piwik\Plugins\VisitsSummary\API':
                    $result = new DataTable();
                    $result->addRowFromSimpleArray(array('label' => 'visits label', 'nb_visits' => 1));
                    return $result;
                case '\Piwik\Plugins\UserCountry\API':
                    throw new \Exception("error");
                case '\Piwik\Plugins\Referrers\API':
                    $result = new DataTable();
                    $result->addRowFromSimpleArray(array('label' => 'referrers label', 'nb_visits' => 1));
                    return $result;
                case '\Piwik\Plugins\API\API':
                case '\Piwik\Plugins\Dashboard\API':
                case '\Piwik\Plugins\LanguagesManager\API':
                    return $realProxy->call($className, $methodName, $parametersRequest);
                default:
                    throw new \Exception("Unexpected method $className::$methodName.");
            }
        });
        StaticContainer::getContainer()->set(Proxy::class, $mockProxy);

        $idReport = APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            array(
                'VisitsSummary_get',
                'UserCountry_getCountry',
                'Referrers_getWebsites',
            ),
            array(ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY)
        );

        ob_start();
        $result = APIScheduledReports::getInstance()->generateReport(
            $idReport,
            Date::factory('now')->toString(),
            $language = false,
            $outputType = APIScheduledReports::OUTPUT_RETURN
        );
        ob_end_clean();

        self::assertStringContainsString('id="VisitsSummary_get"', $result);
        self::assertStringContainsString('id="Referrers_getWebsites"', $result);
        self::assertStringNotContainsString('id="UserCountry_getCountry"', $result);
    }

    public function testGenerateReportUsesNameForFilenameAndFrontPage()
    {
        $realProxy = new Proxy();

        $mockProxy = $this->getMockBuilder('Piwik\API\Proxy')->setMethods(array('call'))->getMock();
        $mockProxy->expects($this->any())->method('call')->willReturnCallback(function ($className, $methodName, $parametersRequest) use ($realProxy) {
            switch ($className) {
                case '\Piwik\Plugins\VisitsSummary\API':
                    $result = new DataTable();
                    $result->addRowFromSimpleArray(array('label' => 'visits label', 'nb_visits' => 1));
                    return $result;
                case '\Piwik\Plugins\API\API':
                case '\Piwik\Plugins\Dashboard\API':
                case '\Piwik\Plugins\LanguagesManager\API':
                    return $realProxy->call($className, $methodName, $parametersRequest);
                default:
                    throw new \Exception("Unexpected method $className::$methodName.");
            }
        });
        StaticContainer::getContainer()->set(Proxy::class, $mockProxy);

        Piwik::addAction(APIScheduledReports::GET_REPORT_TYPES_EVENT, function (&$reportTypes) {
            $reportTypes['dummyrepor'] = 'dummyrepor.png';
        });

        Piwik::addAction(APIScheduledReports::GET_REPORT_FORMATS_EVENT, function (&$reportFormats, $reportType) {
            if ($reportType === 'dummyrepor') {
                $reportFormats[ReportRenderer::HTML_FORMAT] = 'html.png';
            }
        });

        Piwik::addAction(APIScheduledReports::GET_REPORT_PARAMETERS_EVENT, function (&$availableParameters, $reportType) {
            if ($reportType === 'dummyrepor') {
                $availableParameters = [
                    ScheduledReports::DISPLAY_FORMAT_PARAMETER => false,
                    ScheduledReports::REPORT_DESCRIPTION_PARAMETER => false,
                ];
            }
        });

        Piwik::addAction(APIScheduledReports::GET_REPORT_METADATA_EVENT, function (&$availableReportData, $reportType, $idSite) {
            if ($reportType === 'dummyrepor') {
                $availableReportData = \Piwik\Plugins\API\API::getInstance()->getReportMetadata($idSite);
            }
        });

        $renderedReport = [
            'filename' => null,
            'frontPageDescription' => null,
        ];
        Piwik::addAction(APIScheduledReports::GET_RENDERER_INSTANCE_EVENT, function (&$reportRenderer, $reportType, $outputType, $report) use (&$renderedReport) {
            // reportType column gets truncated to 10 chars in storage
            if ($reportType !== 'dummyrepor') {
                return;
            }

            $reportRenderer = new class ($renderedReport) extends ReportRenderer {
                private $renderedReport;

                public function __construct(array &$renderedReport)
                {
                    $this->renderedReport = &$renderedReport;
                }

                public function setLocale($locale)
                {
                }

                public function sendToDisk($filename)
                {
                    return $filename;
                }

                public function sendToBrowserDownload($filename)
                {
                    $this->renderedReport['filename'] = $filename;
                }

                public function sendToBrowserInline($filename)
                {
                    $this->renderedReport['filename'] = $filename;
                }

                public function getRenderedReport()
                {
                    return '';
                }

                public function renderFrontPage($reportTitle, $prettyDate, $description, $reportMetadata, $segment)
                {
                    $this->renderedReport['frontPageDescription'] = $description;
                }

                public function renderReport($processedReport)
                {
                }

                public function getAttachments($report, $processedReports, $prettyDate)
                {
                    return [];
                }
            };
        });

        $idReport = APIScheduledReports::getInstance()->addReport(
            1,
            'Weekly traffic overview',
            Schedule::PERIOD_DAY,
            0,
            'dummyrepor',
            ReportRenderer::HTML_FORMAT,
            [
                'VisitsSummary_get',
            ],
            [
                ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY,
                ScheduledReports::REPORT_DESCRIPTION_PARAMETER => 'Metrics for traffic and conversions sent weekly',
            ]
        );

        APIScheduledReports::getInstance()->generateReport(
            $idReport,
            '2024-01-01',
            false,
            APIScheduledReports::OUTPUT_DOWNLOAD
        );

        self::assertStringContainsString('Weekly traffic overview', $renderedReport['filename']);
        self::assertStringNotContainsString('Metrics for traffic and conversions sent weekly', $renderedReport['filename']);
        self::assertSame('Weekly traffic overview', $renderedReport['frontPageDescription']);
    }

    public function testGenerateReportRefusesStreamingOutputInsideNestedApiRequest()
    {
        $this->setNestedApiInvocationCount(2);

        try {
            $this->expectException(Exception::class);
            $this->expectExceptionMessage('A report can only be sent to the browser by the top-level request.');

            APIScheduledReports::getInstance()->generateReport(
                1,
                '2024-01-01',
                false,
                APIScheduledReports::OUTPUT_DOWNLOAD
            );
        } finally {
            $this->setNestedApiInvocationCount(0);
        }
    }

    public function testGenerateReportAllowsNonStreamingOutputInsideNestedApiRequest()
    {
        $this->setNestedApiInvocationCount(2);

        try {
            // the report lookup is only reached when the output mode is not refused upfront
            $this->expectException(Exception::class);
            $this->expectExceptionMessage("Requested report couldn't be found.");

            APIScheduledReports::getInstance()->generateReport(
                1,
                '2024-01-01',
                false,
                APIScheduledReports::OUTPUT_RETURN
            );
        } finally {
            $this->setNestedApiInvocationCount(0);
        }
    }

    public function testGetDisplayDescriptionFallsBackToNameForLegacyReports()
    {
        $report = new GeneratedReport([
            'description' => 'Legacy report name',
            'parameters' => [
                ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY,
            ],
        ], 'title', 'today', '', []);

        self::assertSame('Legacy report name', $report->getDisplayDescription());
    }

    public function testGetDisplayDescriptionUsesNameWhenOptionalDescriptionIsPresent()
    {
        $report = new GeneratedReport([
            'description' => 'Weekly traffic overview',
            'parameters' => [
                ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY,
                ScheduledReports::REPORT_DESCRIPTION_PARAMETER => 'Metrics for traffic and conversions sent weekly',
            ],
        ], 'title', 'today', '', []);

        self::assertSame('Weekly traffic overview', $report->getDisplayDescription());
    }

    /**
     * @dataProvider getValidDatePeriodCombinationsForGenerateReport
     *
     * @param string|false $period
     */
    public function testGenerateReportGeneratesAReportForAllValidDatePeriodCombinations(
        string $date,
        $period
    ): void {
        $idReport = APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            [
                'VisitsSummary_get',
            ],
            [
                ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY,
            ]
        );

        $result = APIScheduledReports::getInstance()->generateReport(
            $idReport,
            $date,
            false,
            APIScheduledReports::OUTPUT_RETURN,
            $period
        );

        self::assertStringContainsString('id="VisitsSummary_get"', $result);

        $effectivePeriod = $period ?: Schedule::PERIOD_DAY;
        $periodTranslationKey = $effectivePeriod === Schedule::PERIOD_RANGE
            ? 'General_DateRangeInPeriodList'
            : 'Intl_Period' . ucfirst($effectivePeriod);
        $expectedHeader = Piwik::translate('ScheduledReports_PleaseFindBelow', [
            Piwik::translate($periodTranslationKey),
            Site::getNameFor(1),
        ]);

        self::assertStringContainsString($expectedHeader, $result);
    }

    /**
     * @return iterable<string, array{string, string|false}>
     */
    public function getValidDatePeriodCombinationsForGenerateReport(): iterable
    {
        yield 'default period' => [
            '2024-01-01',
            false,
        ];

        yield 'single day' => [
            '2024-01-01',
            'day',
        ];

        yield 'single week' => [
            '2024-01-01',
            'week',
        ];

        yield 'single month' => [
            '2024-01-01',
            'month',
        ];

        yield 'single year' => [
            '2024-01-01',
            'year',
        ];

        yield 'custom range' => [
            '2024-01-01,2024-01-02',
            'range',
        ];

        yield 'named range' => [
            'last7',
            'range',
        ];
    }

    public function testGenerateReportUsesDefaultDataPeriodForNeverScheduledReport(): void
    {
        $idReport = APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_NEVER,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            [
                'VisitsSummary_get',
            ],
            [
                ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY,
            ]
        );

        $result = APIScheduledReports::getInstance()->generateReport(
            $idReport,
            '2024-01-01',
            false,
            APIScheduledReports::OUTPUT_RETURN
        );

        $expectedHeader = Piwik::translate('ScheduledReports_PleaseFindBelow', [
            Piwik::translate('Intl_PeriodDay'),
            Site::getNameFor(1),
        ]);

        self::assertStringContainsString($expectedHeader, $result);
        self::assertStringNotContainsString('Intl_PeriodNever', $result);
    }

    public function testGenerateReportThrowsIfMultiplePeriodsRequested()
    {
        $this->expectException(\Piwik\Http\BadRequestException::class);
        $this->expectExceptionMessage('This API method does not support multiple periods.');

        $idReport = APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            array(
                'VisitsSummary_get',
                'UserCountry_getCountry',
                'Referrers_getWebsites',
            ),
            array(ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY)
        );

        APIScheduledReports::getInstance()->generateReport(
            $idReport,
            '2012-03-03,2012-03-23',
            $language = false,
            $outputType = APIScheduledReports::OUTPUT_RETURN
        );
    }

    /**
     * @dataProvider getInvalidDatePeriodCombinationsForGenerateReport
     *
     * @param string|false $period
     */
    public function testGenerateReportThrowsIfInvalidDatePeriodCombinationRequested(
        string $date,
        $period
    ): void {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('General_ExceptionInvalidDateFormat');

        $idReport = APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            [
                'VisitsSummary_get',
            ],
            [
                ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY,
            ]
        );

        APIScheduledReports::getInstance()->generateReport(
            $idReport,
            $date,
            false,
            APIScheduledReports::OUTPUT_RETURN,
            $period
        );
    }

    /**
     * @return iterable<string, array{string, string|false}>
     */
    public function getInvalidDatePeriodCombinationsForGenerateReport(): iterable
    {
        yield 'invalid default period' => [
            '2024-xx-01',
            false,
        ];

        yield 'invalid day' => [
            '2024.01.01',
            'day',
        ];

        yield 'invalid range format' => [
            '2024-01-01//2024-01-02',
            'range',
        ];

        yield 'invalid named range' => [
            'lastTen',
            'range',
        ];
    }

    public function testGenerateReportThrowsIfInvalidReportRequested(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Requested report couldn't be found.");

        APIScheduledReports::getInstance()->generateReport(
            1234567890,
            Date::factory('now')->toString(),
            false,
            APIScheduledReports::OUTPUT_RETURN
        );
    }

    public function testAddReportValidatesEvolutionPeriodForParam()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid evolutionPeriodFor value');

        self::setSuperUser();

        APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            array(
                'VisitsSummary_get',
                'UserCountry_getCountry',
                'Referrers_getWebsites',
            ),
            array(ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY),
            false,
            'garbage'
        );
    }

    public function testAddReportValidatesPeriodParam()
    {
        $invalidPeriod = 'tomorrow';

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage(
            'Report period must be one of the following: day, week, month, year (got ' . $invalidPeriod . ')'
        );

        self::setSuperUser();

        APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            [
                'VisitsSummary_get',
                'UserCountry_getCountry',
                'Referrers_getWebsites',
            ],
            [ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY],
            false,
            'each',
            null,
            $invalidPeriod
        );
    }

    public function testAddReportValidatesEvolutionPeriodNParam()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Evolution period amount must be a positive number');

        self::setSuperUser();

        APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            array(
                'VisitsSummary_get',
                'UserCountry_getCountry',
                'Referrers_getWebsites',
            ),
            array(ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY),
            false,
            'prev',
            -5
        );
    }

    public function testAddReportThrowsIfEvolutionPeriodNParamIsEachAndLastNSupplied()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('The evolutionPeriodN param has no effect when evolutionPeriodFor is "each".');

        self::setSuperUser();

        APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            array(
                'VisitsSummary_get',
                'UserCountry_getCountry',
                'Referrers_getWebsites',
            ),
            array(ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY),
            false,
            'each',
            5
        );
    }

    public function testUpdateReportValidatesPeriodParam()
    {
        $invalidPeriod = 'tomorrow';

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage(
            'Report period must be one of the following: day, week, month, year (got ' . $invalidPeriod . ')'
        );

        self::setSuperUser();

        $idReport = APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            [
                'VisitsSummary_get',
            ],
            [ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY]
        );

        APIScheduledReports::getInstance()->updateReport(
            $idReport,
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            [
                'VisitsSummary_get',
                'UserCountry_getCountry',
                'Referrers_getWebsites',
            ],
            [ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY],
            false,
            'each',
            null,
            $invalidPeriod
        );
    }

    public function testUpdateReportValidatesEvolutionPeriodForParam()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid evolutionPeriodFor value');

        self::setSuperUser();

        $idReport = APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            array(
                'VisitsSummary_get',
            ),
            array(ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY)
        );

        APIScheduledReports::getInstance()->updateReport(
            $idReport,
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            array(
                'VisitsSummary_get',
                'UserCountry_getCountry',
                'Referrers_getWebsites',
            ),
            array(ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY),
            false,
            'garbage'
        );
    }

    public function testUpdateReportValidatesEvolutionPeriodNParam()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Evolution period amount must be a positive number');

        self::setSuperUser();

        $idReport = APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            array(
                'VisitsSummary_get',
            ),
            array(ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY)
        );

        APIScheduledReports::getInstance()->updateReport(
            $idReport,
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            array(
                'VisitsSummary_get',
                'UserCountry_getCountry',
                'Referrers_getWebsites',
            ),
            array(ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY),
            false,
            'prev',
            -5
        );
    }

    public function testUpdateReportThrowsIfEvolutionPeriodNParamIsEachAndLastNSupplied()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('The evolutionPeriodN param has no effect when evolutionPeriodFor is "each".');

        self::setSuperUser();

        $idReport = APIScheduledReports::getInstance()->addReport(
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            array(
                'VisitsSummary_get',
            ),
            array(ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY)
        );

        APIScheduledReports::getInstance()->updateReport(
            $idReport,
            1,
            '',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            array(
                'VisitsSummary_get',
                'UserCountry_getCountry',
                'Referrers_getWebsites',
            ),
            array(ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY),
            false,
            'each',
            5
        );
    }

    public function testAddReportOnlySavesUniqueEmailAddresses()
    {
        $data = array(
            'idsite'      => $this->idSite,
            'description' => 'test description"',
            'type'        => 'email',
            'period'      => Schedule::PERIOD_DAY,
            'period_param' => 'month',
            'hour'        => '4',
            'format'      => 'pdf',
            'reports'     => array('UserCountry_getCountry'),
            'parameters'  => array(
                'displayFormat'    => '1',
                'emailMe'          => true,
                'additionalEmails' => array('test@test.com', 'test@test.com', 't2@test.com', 'test@test.com'),
                'evolutionGraph'   => true,
            ),
        );

        self::addReport($data);

        // Testing getReports without parameters
        $tmp = APIScheduledReports::getInstance()->getReports();
        $report = reset($tmp);
        $additionalEmails = $report['parameters']['additionalEmails'];
        $expectedEmails = array('test@test.com', 't2@test.com');
        $this->assertReportsEqual($expectedEmails, $additionalEmails);
    }

    public function testAddReportSavesEachSelectedReportOnceInSelectionOrder()
    {
        $data = self::getDailyPDFReportData($this->idSite);
        $data['reports'] = ['UserCountry_getCountry', 'UserCountry_getContinent', 'UserCountry_getCountry'];

        $idReport = self::addReport($data);

        $reports = APIScheduledReports::getInstance()->getReports($idSite = false, $period = false, $idReport);
        $this->assertSame(['UserCountry_getCountry', 'UserCountry_getContinent'], reset($reports)['reports']);
    }

    public function testUpdateReportSavesEachSelectedReportOnceInSelectionOrder()
    {
        $idReport = self::addReport(self::getDailyPDFReportData($this->idSite));

        $data = self::getMonthlyEmailReportData($this->idSite);
        $data['reports'] = ['UserCountry_getContinent', 'UserCountry_getCountry', 'UserCountry_getContinent'];
        self::updateReport($idReport, $data);

        $reports = APIScheduledReports::getInstance()->getReports($idSite = false, $period = false, $idReport);
        $this->assertSame(['UserCountry_getContinent', 'UserCountry_getCountry'], reset($reports)['reports']);
    }

    public function testGenerateReportWithCustomOrderIncludesEachStoredReportOnce()
    {
        $idReport = APIScheduledReports::getInstance()->addReport(
            $this->idSite,
            'Custom order',
            Schedule::PERIOD_DAY,
            0,
            ScheduledReports::EMAIL_TYPE,
            ReportRenderer::HTML_FORMAT,
            ['UserCountry_getCountry', 'UserCountry_getContinent'],
            [
                ScheduledReports::DISPLAY_FORMAT_PARAMETER => ScheduledReports::DISPLAY_FORMAT_TABLES_ONLY,
                ScheduledReports::ENFORCE_ORDER_PARAMETER => true,
            ]
        );

        // a stored list that names a report twice
        Db::query(
            'UPDATE ' . Common::prefixTable('report') . ' SET reports = ? WHERE idreport = ?',
            [json_encode(['UserCountry_getContinent', 'UserCountry_getCountry', 'UserCountry_getContinent']), $idReport]
        );
        APIScheduledReports::$cache = [];

        $processedReportIds = [];
        Piwik::addAction(APIScheduledReports::PROCESS_REPORTS_EVENT, function (&$processedReports) use (&$processedReportIds) {
            $processedReportIds = array_column(array_column($processedReports, 'metadata'), 'uniqueId');
        });

        $result = APIScheduledReports::getInstance()->generateReport(
            $idReport,
            Date::factory('now')->toString(),
            $language = false,
            $outputType = APIScheduledReports::OUTPUT_RETURN
        );

        $this->assertSame(['UserCountry_getContinent', 'UserCountry_getCountry'], $processedReportIds);
        $this->assertSame(1, substr_count($result, 'id="UserCountry_getContinent"'));
        $this->assertSame(1, substr_count($result, 'id="UserCountry_getCountry"'));
    }

    private function assertReportsEqual($report, $data)
    {
        foreach ($data as $key => $value) {
            if ($key == 'description') {
                $value = substr($value, 0, 250);
            }
            $this->assertEquals($value, $report[$key], "Error for $key for report " . var_export($report, true) . " and data " . var_export($data, true));
        }
    }

    private static function addReport($data)
    {
        $idReport = APIScheduledReports::getInstance()->addReport(
            $data['idsite'],
            $data['description'],
            $data['period'],
            $data['hour'],
            $data['type'],
            $data['format'],
            $data['reports'],
            $data['parameters'],
            $idSegment = false,
            $evolutionPeriodFor = 'prev',
            $evolutionPeriodN = null,
            $periodParam = isset($data['period_param']) ? $data['period_param'] : null
        );
        return $idReport;
    }

    /**
     * @param int|false $idSegment
     */
    private function addReportWithSegment(string $description, $idSegment): int
    {
        return (int) APIScheduledReports::getInstance()->addReport(
            $this->idSite,
            $description,
            Schedule::PERIOD_DAY,
            '4',
            'email',
            'pdf',
            ['UserCountry_getCountry'],
            ['displayFormat' => '1', 'emailMe' => true, 'evolutionGraph' => false],
            $idSegment
        );
    }

    private function getReportIds(array $reports): array
    {
        return array_map(function ($report) {
            return (int) $report['idreport'];
        }, $reports);
    }

    private function setViewUser(string $login): void
    {
        FakeAccess::clearAccess(false, [], [$this->idSite], $login);
    }

    private function setSuperUserLogin(): void
    {
        FakeAccess::clearAccess(true, [], [], 'superUserLogin');
    }

    private static function getDailyPDFReportData($idSite)
    {
        return array(
            'idsite'      => $idSite,
            'description' => 'test description"',
            'period'      => Schedule::PERIOD_DAY,
            'hour'        => '7',
            'type'        => 'email',
            'format'      => 'pdf',
            'reports'     => array('UserCountry_getCountry'),
            'parameters'  => array(
                'displayFormat'    => '1',
                'emailMe'          => true,
                'additionalEmails' => array('test@test.com', 't2@test.com'),
                'evolutionGraph'   => false,
            ),
        );
    }

    private static function getMonthlyEmailReportData($idSite)
    {
        return array(
            'idsite'      => $idSite,
            'description' => 'very very long and possibly truncated description. very very long and possibly truncated description. very very long and possibly truncated description. very very long and possibly truncated description. very very long and possibly truncated description. ',
            'period'      => Schedule::PERIOD_MONTH,
            'hour'        => '0',
            'type'        => 'email',
            'format'      => 'pdf',
            'reports'     => array('UserCountry_getContinent'),
            'parameters'  => array(
                'displayFormat'    => '1',
                'emailMe'          => false,
                'additionalEmails' => array('blabla@ec.fr'),
                'evolutionGraph'   => false,
                'enforceOrder' => true,
            ),
        );
    }

    private static function updateReport($idReport, $data)
    {
        APIScheduledReports::getInstance()->updateReport(
            $idReport,
            $data['idsite'],
            $data['description'],
            $data['period'],
            $data['hour'],
            $data['type'],
            $data['format'],
            $data['reports'],
            $data['parameters']
        );
        return $idReport;
    }

    private static function setSuperUser()
    {
        FakeAccess::$superUser = true;
    }

    public function provideContainerConfig()
    {
        return array(
            'Piwik\Access' => new FakeAccess(),
        );
    }

    private function setAnonymous()
    {
        FakeAccess::clearAccess();
        FakeAccess::$identity = 'anonymous';
    }

    private function setNestedApiInvocationCount(int $count): void
    {
        $reflectionProperty = new ReflectionProperty(Request::class, 'nestedApiInvocationCount');
        $reflectionProperty->setAccessible(true);
        $reflectionProperty->setValue(null, $count);
    }
}
