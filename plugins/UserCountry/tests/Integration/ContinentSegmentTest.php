<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\UserCountry\tests\Integration;

use Piwik\API\Request;
use Piwik\Common;
use Piwik\Config;
use Piwik\DataTable;
use Piwik\Db;
use Piwik\Plugins\Goals\API as GoalsAPI;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

use function Piwik\Plugins\UserCountry\continentTranslate;

/**
 * @group UserCountry
 * @group Plugins
 */
class ContinentSegmentTest extends IntegrationTestCase
{
    /**
     * @var int
     */
    private $idSite;

    /**
     * @var string
     */
    private $date = '2015-01-02';

    public function setUp(): void
    {
        parent::setUp();

        Fixture::createSuperUser(true);
        $this->idSite = Fixture::createWebsite('2015-01-01 00:00:00');
        $idGoal = GoalsAPI::getInstance()->addGoal($this->idSite, 'Converted', 'manually', '', 'contains');

        // two European, two South American, one North American, one Asian, one unknown and one unlisted country
        foreach (['fr', 'de', 'br', 'ar', 'us', 'jp', 'xx', 'zz'] as $index => $country) {
            $tracker = Fixture::getTracker($this->idSite, $this->date . ' ' . (10 + $index) . ':00:00');
            $tracker->setCountry($country);
            $tracker->setIp('10.0.0.' . ($index + 1));
            Fixture::checkResponse($tracker->doTrackPageView('/page-' . $index));
            Fixture::checkResponse($tracker->doTrackGoal($idGoal));
        }
    }

    /**
     * @dataProvider getContinentSegments
     */
    public function testSegmentMatchesTheCountriesOfTheContinent(string $segment, array $expectedCountries): void
    {
        $this->assertSame($expectedCountries, $this->getCountriesInSegment($segment));
    }

    public function getContinentSegments(): iterable
    {
        yield 'is Europe' => ['continentCode==eur', ['de', 'fr']];
        yield 'is South America' => ['continentCode==ams', ['ar', 'br']];
        yield 'is not Europe' => ['continentCode!=eur', ['ar', 'br', 'jp', 'us', 'xx', 'zz']];
        yield 'is not South America' => ['continentCode!=ams', ['de', 'fr', 'jp', 'us', 'xx', 'zz']];
        yield 'is neither Europe nor South America' => ['continentCode!=eur;continentCode!=ams', ['jp', 'us', 'xx', 'zz']];
        yield 'is Europe or not South America' => ['continentCode==eur,continentCode!=ams', ['de', 'fr', 'jp', 'us', 'xx', 'zz']];
        yield 'contains Europe' => ['continentCode=@eur', ['de', 'fr']];
        yield 'does not contain Europe' => ['continentCode!@eur', ['ar', 'br', 'jp', 'us', 'xx', 'zz']];
        yield 'contains am' => ['continentCode=@am', ['ar', 'br', 'us']];
        yield 'starts with am' => ['continentCode=^am', ['ar', 'br', 'us']];
        yield 'ends with s' => ['continentCode=$s', ['ar', 'br']];
        yield 'is Europe in upper case' => ['continentCode==EUR', ['de', 'fr']];
        yield 'is not empty' => ['continentCode!=', ['ar', 'br', 'de', 'fr', 'jp', 'us', 'xx', 'zz']];
        yield 'is empty' => ['continentCode==', []];
        yield 'is unknown' => ['continentCode==unk', ['xx', 'zz']];
        yield 'is not unknown' => ['continentCode!=unk', ['ar', 'br', 'de', 'fr', 'jp', 'us']];
        yield 'contains unknown' => ['continentCode=@unk', ['xx', 'zz']];
        yield 'does not contain unknown' => ['continentCode!@unk', ['ar', 'br', 'de', 'fr', 'jp', 'us']];
        yield 'a quote stays in the value' => ["continentCode==eur' OR 'a", []];
        yield 'an underscore is not a wildcard' => ['continentCode=@e_r', []];
    }

    public function testSegmentOfEachContinentMatchesTheContinentReport(): void
    {
        /** @var DataTable $report */
        $report = Request::processRequest('UserCountry.getContinent', [
            'idSite' => $this->idSite,
            'period' => 'day',
            'date' => $this->date,
            'format' => 'original',
        ]);

        // the rows are labelled with the translated continent name only
        $visitsByContinentName = [];
        foreach ($report->getRows() as $row) {
            $visitsByContinentName[$row->getColumn('label')] = (int) $row->getColumn('nb_visits');
        }

        foreach (['afr', 'amc', 'amn', 'ams', 'ant', 'asi', 'eur', 'oce', 'unk'] as $continentCode) {
            self::assertSame(
                $visitsByContinentName[continentTranslate($continentCode)] ?? 0,
                $this->getVisitsInSegment('continentCode==' . $continentCode),
                $continentCode
            );
        }
    }

    public function testIsNotAppliesToConversionsWithoutTheSegmentsCache(): void
    {
        // the segment SQL then joins log_visit to the conversions query, instead of a temporary table of the visits
        Config::getInstance()->General['enable_segments_cache'] = 0;

        /** @var DataTable $goals */
        $goals = Request::processRequest('Goals.get', [
            'idSite' => $this->idSite,
            'period' => 'day',
            'date' => $this->date,
            'segment' => 'continentCode!=eur',
            'format' => 'original',
        ]);
        $this->assertSame(6, (int) $goals->getFirstRow()->getColumn('nb_conversions'));
    }

    public function testIsNotAppliesToConversionsAndTheVisitorLog(): void
    {
        /** @var DataTable $goals */
        $goals = Request::processRequest('Goals.get', [
            'idSite' => $this->idSite,
            'period' => 'day',
            'date' => $this->date,
            'segment' => 'continentCode!=eur',
            'format' => 'original',
        ]);
        $this->assertSame(6, (int) $goals->getFirstRow()->getColumn('nb_conversions'));

        /** @var DataTable $visits */
        $visits = Request::processRequest('Live.getLastVisitsDetails', [
            'idSite' => $this->idSite,
            'period' => 'day',
            'date' => $this->date,
            'segment' => 'continentCode!=eur',
            'format' => 'original',
        ]);
        $countries = $visits->getColumn('countryCode');
        sort($countries);
        $this->assertSame(['ar', 'br', 'jp', 'us', 'xx', 'zz'], $countries);
    }

    public function testIsNotAppliesToTheVisitorLogOnALongRangeWithAHighLimit(): void
    {
        /** @var DataTable $visits */
        $visits = Request::processRequest('Live.getLastVisitsDetails', [
            'idSite' => $this->idSite,
            'period' => 'range',
            'date' => '2014-01-01,2015-12-31',
            'segment' => 'continentCode!=eur',
            'filter_limit' => 10000,
            'format' => 'original',
        ]);
        $countries = $visits->getColumn('countryCode');
        sort($countries);
        $this->assertSame(['ar', 'br', 'jp', 'us', 'xx', 'zz'], $countries);
    }

    public function testIsNotCombinesWithAPageConditionInTheVisitorLog(): void
    {
        // the visitor log then selects the visits through a subquery on their actions
        /** @var DataTable $visits */
        $visits = Request::processRequest('Live.getLastVisitsDetails', [
            'idSite' => $this->idSite,
            'period' => 'day',
            'date' => $this->date,
            'segment' => 'continentCode!=eur;pageTitle=@page-',
            'format' => 'original',
        ]);
        $countries = $visits->getColumn('countryCode');
        sort($countries);
        $this->assertSame(['ar', 'br', 'jp', 'us', 'xx', 'zz'], $countries);
    }

    public function testIsNotAppliesToActionsWithoutTheSegmentsCache(): void
    {
        // the segment SQL then joins log_visit to the actions query
        Config::getInstance()->General['enable_segments_cache'] = 0;

        /** @var DataTable $actions */
        $actions = Request::processRequest('Actions.get', [
            'idSite' => $this->idSite,
            'period' => 'day',
            'date' => $this->date,
            'segment' => 'continentCode!=eur',
            'format' => 'original',
        ]);
        $this->assertSame(6, (int) $actions->getFirstRow()->getColumn('nb_pageviews'));
    }

    /**
     * @dataProvider getPeriods
     */
    public function testIsNotAppliesToALongerPeriod(string $period, string $date): void
    {
        /** @var DataTable $table */
        $table = Request::processRequest('VisitsSummary.get', [
            'idSite' => $this->idSite,
            'period' => $period,
            'date' => $date,
            'segment' => 'continentCode!=eur',
            'format' => 'original',
        ]);
        $this->assertSame(6, (int) $table->getFirstRow()->getColumn('nb_visits'));
    }

    public function getPeriods(): iterable
    {
        yield 'week' => ['week', '2015-01-02'];
        yield 'month' => ['month', '2015-01-02'];
        yield 'range' => ['range', '2015-01-01,2015-01-03'];
    }

    public function testIsNotAppliesToEachOfSeveralSites(): void
    {
        $idSite2 = Fixture::createWebsite('2015-01-01 00:00:00');
        foreach (['fr', 'us', 'jp'] as $index => $country) {
            $tracker = Fixture::getTracker($idSite2, $this->date . ' ' . (10 + $index) . ':00:00');
            $tracker->setCountry($country);
            $tracker->setIp('10.0.1.' . ($index + 1));
            Fixture::checkResponse($tracker->doTrackPageView('/page-' . $index));
        }

        /** @var DataTable\Map $sites */
        $sites = Request::processRequest('VisitsSummary.get', [
            'idSite' => 'all',
            'period' => 'day',
            'date' => $this->date,
            'segment' => 'continentCode!=eur',
            'format' => 'original',
        ]);

        $visitsBySite = [];
        foreach ($sites->getDataTables() as $idSite => $table) {
            $visitsBySite[(int) $idSite] = (int) $table->getFirstRow()->getColumn('nb_visits');
        }
        $this->assertEquals([$this->idSite => 6, $idSite2 => 2], $visitsBySite);
    }

    public function testIsNotKeepsTheVisitsWithoutCountry(): void
    {
        $tracker = Fixture::getTracker($this->idSite, $this->date . ' 20:00:00');
        $tracker->setIp('10.0.0.100');
        Fixture::checkResponse($tracker->doTrackPageView('/no-country'));

        $logVisit = Common::prefixTable('log_visit');
        Db::query("UPDATE `$logVisit` SET location_country = NULL WHERE idvisit = ?", [Db::fetchOne("SELECT MAX(idvisit) FROM `$logVisit`")]);

        $this->assertSame(9, $this->getVisitsInSegment(''));
        $this->assertSame(2, $this->getVisitsInSegment('continentCode==eur'));
        $this->assertSame(7, $this->getVisitsInSegment('continentCode!=eur'));
        $this->assertSame(7, $this->getVisitsInSegment('continentCode!@eur'));
        $this->assertSame(7, $this->getVisitsInSegment('countryCode!=fr;countryCode!=de'));
        // a visit without a country is on the Unknown continent, as in the Continent report
        $this->assertSame(3, $this->getVisitsInSegment('continentCode==unk'));
        $this->assertSame(0, $this->getVisitsInSegment('continentCode=='));
    }

    public function testTheLegacyTibetCodeIsInAsia(): void
    {
        $tracker = Fixture::getTracker($this->idSite, $this->date . ' 20:00:00');
        $tracker->setIp('10.0.0.100');
        Fixture::checkResponse($tracker->doTrackPageView('/tibet'));

        // current geolocation no longer stores the legacy code, older visits may hold it
        $logVisit = Common::prefixTable('log_visit');
        Db::query("UPDATE `$logVisit` SET location_country = 'ti' WHERE idvisit = ?", [Db::fetchOne("SELECT MAX(idvisit) FROM `$logVisit`")]);

        $this->assertSame(2, $this->getVisitsInSegment('continentCode==asi'));
        $this->assertSame(7, $this->getVisitsInSegment('continentCode!=asi'));
        $this->assertSame(2, $this->getVisitsInSegment('continentCode==unk'));
    }

    public function testACountryCodeStoredInUpperCaseIsOnItsContinentAsInTheCountrySegment(): void
    {
        $tracker = Fixture::getTracker($this->idSite, $this->date . ' 20:00:00');
        $tracker->setIp('10.0.0.100');
        Fixture::checkResponse($tracker->doTrackPageView('/upper-case'));

        // the tracker stores lower-case codes, a code may still be stored otherwise, eg. by an authenticated override
        $logVisit = Common::prefixTable('log_visit');
        Db::query("UPDATE `$logVisit` SET location_country = 'FR' WHERE idvisit = ?", [Db::fetchOne("SELECT MAX(idvisit) FROM `$logVisit`")]);

        $this->assertSame('eur', Common::getContinent('FR'));
        $this->assertSame(2, $this->getVisitsInSegment('countryCode==fr'));
        $this->assertSame(3, $this->getVisitsInSegment('continentCode==eur'));
        $this->assertSame(6, $this->getVisitsInSegment('continentCode!=eur'));
        $this->assertSame(2, $this->getVisitsInSegment('continentCode==unk'));
    }

    private function getVisitsInSegment(string $segment): int
    {
        /** @var DataTable $table */
        $table = Request::processRequest('VisitsSummary.get', [
            'idSite' => $this->idSite,
            'period' => 'day',
            'date' => $this->date,
            'segment' => $segment,
            'format' => 'original',
        ]);

        return (int) $table->getFirstRow()->getColumn('nb_visits');
    }

    /**
     * @return string[]
     */
    private function getCountriesInSegment(string $segment): array
    {
        /** @var DataTable $table */
        $table = Request::processRequest('UserCountry.getCountry', [
            'idSite' => $this->idSite,
            'period' => 'day',
            'date' => $this->date,
            'segment' => $segment,
            'format' => 'original',
        ]);

        // the label holds the country name, the code is kept as metadata
        $countries = $table->getRowsMetadata('code');
        sort($countries);

        return $countries;
    }
}
