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
use Piwik\Config;
use Piwik\DataTable;
use Piwik\Db;
use Piwik\Metrics;
use Piwik\Plugins\Goals\API as GoalsAPI;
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

    public function testEachSpellingOfALocationKeepsItsOwnRowAndGoals(): void
    {
        $idGoal = GoalsAPI::getInstance()->addGoal($this->idSite, 'goal', 'manually', '', 'contains');
        $date = '2024-03-05';

        // the tracker stores location overrides as sent, and the database compares them case- and
        // accent-insensitively. Labels keep the stored spelling, so each spelling is a row with its own goals
        $this->trackVisit("$date 08:00:00", 'DE', 'by', 'Munich', null, 'cccccccccccccccc', $idGoal);
        $this->trackVisit("$date 09:00:00", 'de', 'BY', 'Munich', null, 'dddddddddddddddd', $idGoal);
        $this->trackVisit("$date 10:00:00", 'ch', 'ZH', 'Zürich', null, 'eeeeeeeeeeeeeeee', $idGoal);
        $this->trackVisit("$date 11:00:00", 'ch', 'ZH', 'Zurich', null, 'ffffffffffffffff', $idGoal);

        $expectedLabels = [
            Archiver::COUNTRY_RECORD_NAME => ['DE', 'de', 'ch'],
            Archiver::REGION_RECORD_NAME => ['by|DE', 'BY|de', 'ZH|ch'],
            Archiver::CITY_RECORD_NAME => ['Munich|by|DE', 'Munich|BY|de', 'Zürich|ZH|ch', 'Zurich|ZH|ch'],
        ];

        $archive = Archive::build($this->idSite, 'day', $date);
        foreach ($expectedLabels as $recordName => $labels) {
            $table = $archive->getDataTable($recordName);

            $actualLabels = $table->getColumn('label');
            sort($labels);
            sort($actualLabels);
            self::assertSame($labels, $actualLabels, $recordName);

            foreach ($table->getRows() as $row) {
                $label = $row->getColumn('label');
                $visits = $label === 'ch' || $label === 'ZH|ch' ? 2 : 1;
                self::assertSame($visits, (int) $row->getColumn(Metrics::INDEX_NB_VISITS), $label);
                self::assertSame($visits, (int) $row->getColumn(Metrics::INDEX_GOALS)[$idGoal][Metrics::INDEX_GOAL_NB_CONVERSIONS], $label);
            }
        }
    }

    public function testConversionWithoutAVisitAtItsLocationGetsItsOwnRow(): void
    {
        $idGoal = GoalsAPI::getInstance()->addGoal($this->idSite, 'goal', 'manually', '', 'contains');
        $date = '2024-03-10';

        // the conversion keeps the location the visit had when it converted, the visit takes the later one
        $this->trackVisit("$date 08:00:00", 'de', 'BY', 'Munich', null, 'abababababababab', $idGoal);
        $this->trackVisit("$date 08:10:00", 'fr', 'IDF', 'Paris', null, 'abababababababab');

        $archive = Archive::build($this->idSite, 'day', $date);
        $labels = [
            Archiver::COUNTRY_RECORD_NAME => ['de', 'fr'],
            Archiver::REGION_RECORD_NAME => ['BY|de', 'IDF|fr'],
            Archiver::CITY_RECORD_NAME => ['Munich|BY|de', 'Paris|IDF|fr'],
        ];
        foreach ($labels as $recordName => [$conversionLabel, $visitLabel]) {
            $table = $archive->getDataTable($recordName);
            self::assertSame(2, $table->getRowsCount(), $recordName);

            $conversionRow = $table->getRowFromLabel($conversionLabel);
            self::assertNotFalse($conversionRow, $recordName);
            self::assertSame(0, (int) $conversionRow->getColumn(Metrics::INDEX_NB_VISITS), $recordName);
            self::assertSame(1, (int) $conversionRow->getColumn(Metrics::INDEX_GOALS)[$idGoal][Metrics::INDEX_GOAL_NB_CONVERSIONS], $recordName);

            $visitRow = $table->getRowFromLabel($visitLabel);
            self::assertNotFalse($visitRow, $recordName);
            self::assertSame(1, (int) $visitRow->getColumn(Metrics::INDEX_NB_VISITS), $recordName);
            self::assertFalse($visitRow->getColumn(Metrics::INDEX_GOALS), $recordName);
        }
    }

    public function testSegmentedArchiveWithoutTheSegmentCacheCountsEachVisitorOnce(): void
    {
        Config::getInstance()->General['enable_segments_cache'] = 0;

        // an action segment, so the visits are selected in an inner query
        $table = Archive::build($this->idSite, 'day', self::DATE, 'pageTitle==page')
            ->getDataTable(Archiver::COUNTRY_RECORD_NAME);

        $germany = $table->getRowFromLabel('de');
        self::assertNotFalse($germany);
        self::assertSame(2, (int) $germany->getColumn(Metrics::INDEX_NB_VISITS));
        self::assertSame(1, (int) $germany->getColumn(Metrics::INDEX_NB_UNIQ_VISITORS));
        self::assertSame(1, (int) $germany->getColumn(Metrics::INDEX_NB_USERS));
    }

    private function trackVisit(
        string $dateTime,
        string $country,
        ?string $region,
        ?string $city,
        ?string $userId,
        ?string $visitorId = null,
        ?int $idGoal = null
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
        if ($idGoal !== null) {
            Fixture::checkResponse($tracker->doTrackGoal($idGoal));
        }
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
