<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\UserCountry\tests\Integration;

use Piwik\Archive;
use Piwik\Common;
use Piwik\DataTable;
use Piwik\Db;
use Piwik\Metrics;
use Piwik\Plugins\UserCountry\Archiver;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group UserCountry
 * @group Plugins
 */
class LocationsUniqueVisitorsTest extends IntegrationTestCase
{
    private const DATE = '2024-03-04';

    /**
     * @var int
     */
    private $idSite;

    public function setUp(): void
    {
        parent::setUp();

        Fixture::createSuperUser(true);
        $this->idSite = Fixture::createWebsite('2024-01-01 00:00:00');

        // one logged-in visitor, two visits from different German cities and regions
        $this->trackVisit('2024-03-04 08:00:00', 'de', 'BY', 'Munich', 'user-a');
        $this->trackVisit('2024-03-04 12:00:00', 'de', 'BE', 'Berlin', 'user-a');

        // one anonymous visitor, two visits from different countries without region or city
        $this->trackVisit('2024-03-04 09:00:00', 'fr', null, null, null, 'aaaaaaaaaaaaaaaa');
        $this->trackVisit('2024-03-04 13:00:00', 'it', null, null, null, 'aaaaaaaaaaaaaaaa');

        // region and city '0' keep their label without the country, as they always have. The tracker
        // doesn't store a region '0', so set it on the stored visits.
        $this->trackVisit('2024-03-04 10:00:00', 'nl', 'NH', 'Amsterdam', null, 'bbbbbbbbbbbbbbbb');
        $this->trackVisit('2024-03-04 14:00:00', 'be', 'BRU', 'Brussels', null, 'bbbbbbbbbbbbbbbb');
        Db::query(
            'UPDATE ' . Common::prefixTable('log_visit') . " SET location_region = '0', location_city = '0' WHERE location_country IN ('nl', 'be')"
        );
    }

    public function testCountryCountsEachVisitorOnceAcrossItsCities(): void
    {
        $germany = $this->getRow(Archiver::COUNTRY_RECORD_NAME, 'de');

        self::assertSame(2, (int) $germany->getColumn(Metrics::INDEX_NB_VISITS));
        self::assertSame(1, (int) $germany->getColumn(Metrics::INDEX_NB_UNIQ_VISITORS));
        self::assertSame(1, (int) $germany->getColumn(Metrics::INDEX_NB_USERS));
    }

    public function testUnknownRegionAndCityCountEachVisitorOnceAcrossCountries(): void
    {
        foreach ([Archiver::REGION_RECORD_NAME, Archiver::CITY_RECORD_NAME] as $recordName) {
            $unknown = $this->getRow($recordName, '');

            self::assertSame(2, (int) $unknown->getColumn(Metrics::INDEX_NB_VISITS), $recordName);
            self::assertSame(1, (int) $unknown->getColumn(Metrics::INDEX_NB_UNIQ_VISITORS), $recordName);
        }
    }

    public function testRegionAndCityZeroKeepTheirLabel(): void
    {
        foreach ([Archiver::REGION_RECORD_NAME, Archiver::CITY_RECORD_NAME] as $recordName) {
            $zero = $this->getRow($recordName, '0');

            self::assertSame(2, (int) $zero->getColumn(Metrics::INDEX_NB_VISITS), $recordName);
            self::assertSame(1, (int) $zero->getColumn(Metrics::INDEX_NB_UNIQ_VISITORS), $recordName);
        }
    }

    private function trackVisit(
        string $dateTime,
        string $country,
        ?string $region,
        ?string $city,
        ?string $userId,
        ?string $visitorId = null
    ): void {
        $tracker = Fixture::getTracker($this->idSite, $dateTime, $defaultInit = true, $useLocalTracker = true);
        $tracker->setTokenAuth(Fixture::getTokenAuth());
        $tracker->setCountry($country);
        if ($region !== null) {
            $tracker->setRegion($region);
        }
        if ($city !== null) {
            $tracker->setCity($city);
        }
        if ($userId !== null) {
            $tracker->setUserId($userId);
        }
        if ($visitorId !== null) {
            $tracker->setVisitorId($visitorId);
        }

        Fixture::checkResponse($tracker->doTrackPageView('page'));
    }

    /**
     * Finds a row of an archived record by its raw label (country code, '' for unknown region/city, or '0').
     */
    private function getRow(string $recordName, string $rawLabel): DataTable\Row
    {
        $table = Archive::build($this->idSite, 'day', self::DATE)->getDataTable($recordName);

        $row = $table->getRowFromLabel($rawLabel);
        self::assertNotFalse($row, "No row '$rawLabel' in $recordName");

        return $row;
    }
}
