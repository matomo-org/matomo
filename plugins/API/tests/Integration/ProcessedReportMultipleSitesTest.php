<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\API\tests\Integration;

use Piwik\API\Request;
use Piwik\Http\BadRequestException;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group API
 * @group Plugins
 */
class ProcessedReportMultipleSitesTest extends IntegrationTestCase
{
    private const DATE_RANGE = '2024-01-01,2024-01-03';

    public function setUp(): void
    {
        parent::setUp();

        Fixture::createSuperUser(true);
        foreach (['Site 1', 'Site 2'] as $siteName) {
            $idSite = Fixture::createWebsite('2023-12-01 00:00:00', 0, $siteName, 'http://example.com');

            $tracker = Fixture::getTracker($idSite, '2024-01-02 10:00:00', true, true);
            $tracker->setIp('10.0.0.1');
            Fixture::checkResponse($tracker->doTrackPageView('/page'));
        }
    }

    public function testRequestingSeveralSitesAndSeveralPeriodsThrowsClearError(): void
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('API.getProcessedReport does not support requesting several sites and several periods at once.');

        $this->getProcessedReport('1,2');
    }

    public function testRequestingOneSiteAndSeveralPeriodsStillReturnsReport(): void
    {
        $report = $this->getProcessedReport('1');

        self::assertSame('prettyDate', $report['reportData']->getKeyName());
        self::assertCount(3, $report['reportData']->getDataTables());
    }

    private function getProcessedReport(string $idSite): array
    {
        return Request::processRequest('API.getProcessedReport', [
            'idSite'    => $idSite,
            'period'    => 'day',
            'date'      => self::DATE_RANGE,
            'apiModule' => 'UserCountry',
            'apiAction' => 'getContinent',
            'format'    => 'original',
        ]);
    }
}
