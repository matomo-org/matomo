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
use Piwik\ArchiveProcessor\Rules;
use Piwik\Config;
use Piwik\Date;
use Piwik\Option;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * Segment values are suggested from the recent visits whichever periods the administrator enabled for the API.
 *
 * @group API
 * @group SuggestedValuesForSegmentTest
 * @group Plugins
 */
class SuggestedValuesForSegmentTest extends IntegrationTestCase
{
    private const FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:120.0) Gecko/20100101 Firefox/120.0';

    private int $idSite;

    /**
     * @var string
     */
    private $enabledPeriodsBackup;

    /**
     * @var mixed
     */
    private $browserArchivingBackup;

    public function setUp(): void
    {
        parent::setUp();

        FakeAccess::$superUser = true;
        Fixture::createSuperUser();

        $this->enabledPeriodsBackup = Config::getInstance()->General['enabled_periods_API'];
        $this->browserArchivingBackup = Option::get(Rules::OPTION_BROWSER_TRIGGER_ARCHIVING);

        $this->idSite = Fixture::createWebsite('2020-01-01 00:00:00');

        $tracker = Fixture::getTracker($this->idSite, Date::now()->subPeriod(5, 'minute')->getDatetime(), true, true);
        $tracker->setTokenAuth(Fixture::getTokenAuth());
        $tracker->setUserAgent(self::FIREFOX);
        Fixture::checkResponse($tracker->doTrackPageView('recent page'));
    }

    public function tearDown(): void
    {
        Config::getInstance()->General['enabled_periods_API'] = $this->enabledPeriodsBackup;

        if ($this->browserArchivingBackup === false) {
            Option::delete(Rules::OPTION_BROWSER_TRIGGER_ARCHIVING);
        } else {
            Option::set(Rules::OPTION_BROWSER_TRIGGER_ARCHIVING, $this->browserArchivingBackup);
        }

        parent::tearDown();
    }

    /**
     * @dataProvider getEnabledPeriodsWithoutRange
     */
    public function testValuesAreSuggestedFromRecentVisitsWhenRangeIsDisabled(string $enabledPeriods): void
    {
        Config::getInstance()->General['enabled_periods_API'] = $enabledPeriods;

        $this->assertSame(['FF'], $this->getSuggestedValues('browserCode'));
    }

    public function getEnabledPeriodsWithoutRange(): iterable
    {
        yield 'month enabled' => ['day,week,month,year'];
        yield 'only year enabled' => ['day,week,year'];
    }

    public function testValuesAreSuggestedFromRecentVisitsWhenRangeIsEnabled(): void
    {
        Config::getInstance()->General['enabled_periods_API'] = 'day,week,month,year,range';

        $this->assertSame(['FF'], $this->getSuggestedValues('browserCode'));
    }

    public function testNoValueIsSuggestedWhenNoPeriodCoveringRecentVisitsIsEnabled(): void
    {
        Config::getInstance()->General['enabled_periods_API'] = 'day,week';

        $this->assertSame([], $this->getSuggestedValues('browserCode'));
    }

    public function testValuesOfSegmentWithSuggestedValuesApiAreSuggestedWhenYearAndRangeAreDisabled(): void
    {
        Option::set(Rules::OPTION_BROWSER_TRIGGER_ARCHIVING, 0);
        Config::getInstance()->General['enabled_periods_API'] = 'day,week,month';

        $this->assertSame(['recent page'], $this->getSuggestedValues('pageTitle'));
    }

    /**
     * @return string[]
     */
    private function getSuggestedValues(string $segmentName): array
    {
        return Request::processRequest('API.getSuggestedValuesForSegment', [
            'segmentName' => $segmentName,
            'idSite' => $this->idSite,
        ]);
    }
}
