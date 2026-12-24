<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\DevicesDetection\tests\Integration;

use Piwik\API\Request;
use Piwik\DataTable;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Tracker\Cache;

/**
 * The browserName segment accepts any client name, including clients that have no browser code in
 * DeviceDetector (mobile apps for example), whose full name is stored for the visit.
 *
 * @group DevicesDetection
 * @group Plugins
 */
class BrowserNameSegmentTest extends IntegrationTestCase
{
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) '
        . 'Chrome/120.0.0.0 Safari/537.36';
    private const SNAPCHAT = 'Snapchat/10.65.6.0 (iPhone12,1; iOS 14.4; gzip)';
    private const MESSENGER = 'Mozilla/5.0 (Linux; Android 10; SM-G973F Build/QP1A.190711.020; wv) AppleWebKit/537.36 '
        . '(KHTML, like Gecko) Version/4.0 Chrome/86.0.4240.198 Mobile Safari/537.36 '
        . '[FB_IAB/Orca-Android;FBAV/290.0.0.15.119;]';
    private const UNRECOGNISED = 'UnrecognisedAgent';

    /** @var int */
    private $idSite;

    public function setUp(): void
    {
        parent::setUp();

        FakeAccess::$superUser = true;

        Fixture::createSuperUser(true);
        $this->idSite = Fixture::createWebsite('2024-01-01 00:00:00', 0, 'Site 1', 'http://example.com');
        Cache::deleteTrackerCache();

        $this->trackVisit(self::CHROME, '2024-01-02 10:00:00');
        $this->trackVisit(self::SNAPCHAT, '2024-01-02 11:00:00');
        $this->trackVisit(self::MESSENGER, '2024-01-02 12:00:00');
        $this->trackVisit(self::UNRECOGNISED, '2024-01-02 13:00:00');
    }

    public function tearDown(): void
    {
        Cache::deleteTrackerCache();

        parent::tearDown();
    }

    /**
     * @dataProvider getSegmentsAndMatchingBrowsers
     */
    public function testBrowserNameSegmentMatchesOnlyVisitsOfThatClient(string $segment, array $expectedBrowsers): void
    {
        $this->assertSame($expectedBrowsers, $this->getVisitBrowserCodes($segment));
    }

    public function getSegmentsAndMatchingBrowsers(): iterable
    {
        yield 'known browser' => ['browserName==Chrome', ['CH']];
        yield 'known browser, other case' => ['browserName==chrome', ['CH']];
        yield 'client without browser code' => ['browserName==Snapchat', ['Snapchat']];
        yield 'client without browser code, name with a space' => ['browserName==Facebook%20Messenger', ['Facebook Messenger']];
        yield 'client without browser code, not equal' => ['browserName!=Snapchat', ['UNK', 'Facebook Messenger', 'CH']];
        yield 'client without browser code, contains' => ['browserName=@Snap', ['Snapchat']];
        yield 'unknown browser' => ['browserName==Unknown', ['UNK']];
        yield 'unknown browser, other case' => ['browserName==unknown', ['UNK']];
        yield 'name no visit has' => ['browserName==Some%20Other%20App', []];
    }

    private function trackVisit(string $userAgent, string $dateTime): void
    {
        $tracker = Fixture::getTracker($this->idSite, $dateTime, $defaultInit = true, $useLocal = true);
        $tracker->setUserAgent($userAgent);
        $tracker->setUrlReferrer('');
        $tracker->setUrl('http://example.com/');
        Fixture::checkResponse($tracker->doTrackPageView('Home'));
    }

    /**
     * @return list<string>
     */
    private function getVisitBrowserCodes(string $segment): array
    {
        /** @var DataTable $visits */
        $visits = Request::processRequest('Live.getLastVisitsDetails', [
            'idSite' => $this->idSite,
            'period' => 'day',
            'date' => '2024-01-02',
            'segment' => $segment,
            'filter_limit' => -1,
        ]);

        return array_values($visits->getColumn('browserCode'));
    }
}
