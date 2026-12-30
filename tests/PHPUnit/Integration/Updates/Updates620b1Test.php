<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\Updates;

use Piwik\Config;
use Piwik\CronArchive\ReArchiveList;
use Piwik\Date;
use Piwik\Log\LoggerInterface;
use Piwik\Plugins\CustomDimensions\API as CustomDimensionsAPI;
use Piwik\Plugins\SegmentEditor\Model as SegmentEditorModel;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\TestLogger;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Updater;
use Piwik\Updates\Updates_6_2_0_b1;
use Psr\Log\LogLevel;

require_once __DIR__ . '/../../../../core/Updates/6.2.0-b1.php';

/**
 * @group Updates
 */
class Updates620b1Test extends IntegrationTestCase
{
    /**
     * @var TestLogger
     */
    private $logger;

    public function provideContainerConfig()
    {
        $this->logger = new TestLogger();

        return [LoggerInterface::class => \Piwik\DI::value($this->logger)];
    }

    public function setUp(): void
    {
        parent::setUp();

        Date::$now = strtotime('2026-03-20 12:00:00');

        Fixture::createWebsite('2015-01-01 00:00:00');
        Fixture::createWebsite('2015-01-01 00:00:00');
    }

    public function tearDown(): void
    {
        Date::$now = null;

        parent::tearDown();
    }

    public function testOnlySavedSegmentsWithAContinentConditionAreRearchived(): void
    {
        $notEurope = $this->createSegment('continentCode!=eur', 0);
        $notSouthAmerica = $this->createSegment('continentCode%21%3Dams', 2);
        $frenchNotInEurope = $this->createSegment('countryCode%3D%3Dfr%3BcontinentCode%21%3Deur', 0);
        // any operator may now select other visits, eg. the legacy Tibet code is now in Asia
        $europeOrContainingAm = $this->createSegment('continentCode==eur,continentCode=@am', 0);
        // core:archive does not archive it, but its archives are still to invalidate
        $notAutoArchived = $this->createSegment('continentCode!=asi', 0, 0, $autoArchive = 0);
        // not parsable, skipped
        $this->createSegment('continentCode', 0);
        // without a Continent condition, skipped
        $this->createSegment('eventAction==continentCode!=eur', 0);
        $this->createSegment('countryCode!=fr', 0);
        $this->createSegment('continentCode!=oce', 0, $deleted = 1);

        $update = new Updates_6_2_0_b1();

        self::assertSame([
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notEurope",
            "./console core:invalidate-report-data --sites=2 --dates=2026-03-01,today --segment=$notSouthAmerica",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$frenchNotInEurope",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$europeOrContainingAm",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notAutoArchived",
        ], array_map('strval', $update->getMigrations(new Updater())));

        $update->doUpdate(new Updater());

        $startDate = Date::factory('2026-03-01')->getTimestamp();
        self::assertSame([
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode!=eur'],
            ['idSites' => [2], 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode%21%3Dams'],
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'countryCode%3D%3Dfr%3BcontinentCode%21%3Deur'],
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode==eur,continentCode=@am'],
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode!=asi'],
        ], $this->getReArchiveEntries());
    }

    public function testASegmentIsRearchivedFromWhereItsBackfillStarts(): void
    {
        Config::getInstance()->General['process_new_segments_from'] = 'segment_creation_time';
        $this->createSegment('continentCode!=eur', 0, 0, 1, '2026-03-10 08:00:00');
        // created before the current month, rearchived from its start
        $this->createSegment('continentCode!=asi', 0, 0, 1, '2026-02-01 08:00:00');
        // created today, nothing to rearchive
        $this->createSegment('continentCode!=ams', 0, 0, 1, '2026-03-20 08:00:00');

        (new Updates_6_2_0_b1())->doUpdate(new Updater());

        self::assertSame([
            Date::factory('2026-03-10')->getTimestamp(),
            Date::factory('2026-03-01')->getTimestamp(),
        ], array_column($this->getReArchiveEntries(), 'startDate'));
    }

    public function testASegmentWithoutACreationDateIsRearchivedFromTheStartOfTheMonth(): void
    {
        $this->createSegment('continentCode!=eur', 0, 0, 1, '0000-00-00 00:00:00');
        $this->createSegment('continentCode!=asi', 0);

        (new Updates_6_2_0_b1())->doUpdate(new Updater());

        $startDate = Date::factory('2026-03-01')->getTimestamp();
        self::assertSame(
            [['continentCode!=eur', $startDate], ['continentCode!=asi', $startDate]],
            array_map(function (array $entry) {
                return [$entry['segment'], $entry['startDate']];
            }, $this->getReArchiveEntries())
        );
    }

    public function testNothingIsRearchivedOnTheFirstDayOfTheMonth(): void
    {
        Date::$now = strtotime('2026-03-01 12:00:00');
        $this->createSegment('continentCode!=eur', 0);

        self::assertSame([], (new Updates_6_2_0_b1())->getMigrations(new Updater()));
    }

    public function testASegmentNoLongerValidIsSkippedWithANotice(): void
    {
        $removedPlugin = $this->createSegment('continentCode!=eur;segmentOfARemovedPlugin==x', 0);
        $this->createSegment('continentCode!=ams', 0);

        (new Updates_6_2_0_b1())->doUpdate(new Updater());

        self::assertSame(['continentCode!=ams'], array_column($this->getReArchiveEntries(), 'segment'));
        self::assertSame([$removedPlugin], $this->getSegmentsOfNotices('is not valid for its sites'));
    }

    public function testASegmentOfADeletedSiteIsSkippedWithANotice(): void
    {
        // segments of a site deleted before Matomo 4 were left in place
        $ofDeletedSite = $this->createSegment('continentCode!=eur', 99);
        $this->createSegment('continentCode!=asi', 2);

        (new Updates_6_2_0_b1())->doUpdate(new Updater());

        self::assertSame([[2]], array_column($this->getReArchiveEntries(), 'idSites'));
        self::assertSame([$ofDeletedSite], $this->getSegmentsOfNotices('is on a site that no longer exists'));
    }

    public function testASegmentOfEverySiteValidOnlyOnSomeSitesIsSkippedWithANotice(): void
    {
        CustomDimensionsAPI::getInstance()->configureNewCustomDimension(1, 'Plan', 'visit', true);
        $notEuropePremium = $this->createSegment('continentCode!=eur;dimension1==premium', 0);
        $ofSite1 = $this->createSegment('continentCode!=eur;dimension1==premium', 1);

        // a command for all sites would fail, as the custom dimension is only a segment in the context of a site
        self::assertSame(
            ["./console core:invalidate-report-data --sites=1 --dates=2026-03-01,today --segment=$ofSite1"],
            array_map('strval', (new Updates_6_2_0_b1())->getMigrations(new Updater()))
        );
        self::assertSame([$notEuropePremium], $this->getSegmentsOfNotices('is not valid for its sites'));
    }

    public function testOnlyTheCommandsAreListedWhenRearchivingIsTurnedOff(): void
    {
        Config::getInstance()->General['rearchive_reports_in_past_last_n_months'] = 0;
        $notEurope = $this->createSegment('continentCode!=eur', 0);

        $update = new Updates_6_2_0_b1();
        self::assertSame(
            ["./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notEurope"],
            array_map('strval', $update->getMigrations(new Updater()))
        );

        $update->doUpdate(new Updater());

        self::assertSame([], (new ReArchiveList())->getAll());
    }

    private function createSegment(
        string $definition,
        int $idSite,
        int $deleted = 0,
        int $autoArchive = 1,
        string $tsCreated = '2015-01-01 00:00:00'
    ): int {
        return (int) (new SegmentEditorModel())->createSegment([
            'name' => $definition,
            'definition' => $definition,
            'login' => 'superUserLogin',
            'enable_all_users' => 1,
            'enable_only_idsite' => $idSite,
            'auto_archive' => $autoArchive,
            'ts_created' => $tsCreated,
            'deleted' => $deleted,
        ]);
    }

    private function getReArchiveEntries(): array
    {
        return array_map(function ($item) {
            return json_decode($item, true);
        }, (new ReArchiveList())->getAll());
    }

    /**
     * @return int[] the segments of the notices logged with this text
     */
    private function getSegmentsOfNotices(string $text): array
    {
        $segments = [];
        foreach ($this->logger->recordsByLevel[LogLevel::NOTICE] ?? [] as $record) {
            if (str_contains($record['message'], $text)) {
                $segments[] = $record['context']['segment'];
            }
        }

        return $segments;
    }
}
