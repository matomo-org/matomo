<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\Updates;

use Piwik\ArchiveProcessor\Rules;
use Piwik\Common;
use Piwik\Config;
use Piwik\CronArchive\ReArchiveList;
use Piwik\DataAccess\ArchiveTableCreator;
use Piwik\DataAccess\ArchiveWriter;
use Piwik\DataAccess\Model as ArchiveModel;
use Piwik\Date;
use Piwik\Db;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Plugins\CustomDimensions\API as CustomDimensionsAPI;
use Piwik\Plugins\SegmentEditor\Model as SegmentEditorModel;
use Piwik\Segment;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\TestLogger;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Updater;
use Piwik\Updates\Updates_6_1_0_b3;
use Psr\Log\LogLevel;

require_once __DIR__ . '/../../../../core/Updates/6.1.0-b3.php';

/**
 * @group Updates
 */
class Updates610b3Test extends IntegrationTestCase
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
        $notContainingAsia = $this->createSegment('continentCode!@asi', 0);
        $frenchNotInEurope = $this->createSegment('countryCode%3D%3Dfr%3BcontinentCode%21%3Deur', 0);
        $containingAm = $this->createSegment('continentCode=@am', 0);
        $unknown = $this->createSegment('continentCode==unk', 0);
        $europeOrNotAsia = $this->createSegment('continentCode==eur,continentCode!=asi', 0);
        // the legacy Tibet code is now in Asia, and a code stored in upper case is mapped whatever the collation
        $europe = $this->createSegment('continentCode==eur', 0);
        $europeAndAsia = $this->createSegment('continentCode==EUR;continentCode==asi', 0);
        // a visit without a country is no longer empty, but on the Unknown continent
        $notEmpty = $this->createSegment('continentCode!=', 0);
        $empty = $this->createSegment('continentCode==', 0);
        // saved again by other users, encoded or not, rearchived once
        $this->createSegment('continentCode!=eur', 0);
        $this->createSegment('continentCode%21%3Deur', 0);
        // not parsable, skipped
        $this->createSegment('continentCode', 0);
        // without a Continent condition, skipped
        $this->createSegment('eventAction==continentCode!=eur', 0);
        $this->createSegment('countryCode!=fr', 0);
        $this->createSegment('continentCode!=asi', 0, $deleted = 1);

        $update = new Updates_6_1_0_b3();
        $hints = array_map('strval', $update->getMigrations(new Updater()));

        self::assertSame([
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notEurope",
            "./console core:invalidate-report-data --sites=2 --dates=2026-03-01,today --segment=$notSouthAmerica",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notContainingAsia",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$frenchNotInEurope",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$containingAm",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$unknown",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$europeOrNotAsia",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$europe",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$europeAndAsia",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notEmpty",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$empty",
        ], $hints);

        $update->doUpdate(new Updater());

        $startDate = Date::factory('2026-03-01')->getTimestamp();
        self::assertSame([
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode!=eur'],
            ['idSites' => [2], 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode%21%3Dams'],
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode!@asi'],
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'countryCode%3D%3Dfr%3BcontinentCode%21%3Deur'],
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode=@am'],
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode==unk'],
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode==eur,continentCode!=asi'],
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode==eur'],
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode==EUR;continentCode==asi'],
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode!='],
            ['idSites' => 'all', 'pluginName' => null, 'report' => null, 'startDate' => $startDate, 'segment' => 'continentCode=='],
        ], $this->getReArchiveEntries());
    }

    public function testASegmentIsRearchivedFromWhereItsBackfillStarts(): void
    {
        Config::getInstance()->General['process_new_segments_from'] = 'segment_creation_time';
        $notEurope = $this->createSegment('continentCode!=eur', 0, 0, 1, '2026-03-10 08:00:00');
        // saved again earlier by another user, both are rearchived from the earliest date
        $this->createSegment('continentCode%21%3Deur', 0, 0, 1, '2026-03-05 08:00:00');
        // created before the current month, rearchived from its start
        $notAsia = $this->createSegment('continentCode!=asi', 0, 0, 1, '2026-02-01 08:00:00');
        // created today, nothing to rearchive
        $this->createSegment('continentCode!=ams', 0, 0, 1, '2026-03-20 08:00:00');

        $update = new Updates_6_1_0_b3();
        self::assertSame([
            "./console core:invalidate-report-data --sites=all --dates=2026-03-05,today --segment=$notEurope",
            "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notAsia",
        ], array_map('strval', $update->getMigrations(new Updater())));

        $update->doUpdate(new Updater());

        self::assertSame([
            Date::factory('2026-03-05')->getTimestamp(),
            Date::factory('2026-03-01')->getTimestamp(),
        ], array_column($this->getReArchiveEntries(), 'startDate'));
    }

    public function testNothingIsRearchivedOnTheFirstDayOfTheMonth(): void
    {
        Date::$now = strtotime('2026-03-01 12:00:00');
        $this->createSegment('continentCode!=eur', 0);

        self::assertSame([], (new Updates_6_1_0_b3())->getMigrations(new Updater()));
    }

    public function testTheArchivesOfASegmentNotAutoArchivedAreOnlyInvalidated(): void
    {
        $idSegment = $this->createSegment('continentCode!=eur', 0, 0, $autoArchive = 0);
        $archiveTable = ArchiveTableCreator::getNumericTable(Date::factory('2026-03-10'), true);
        $idArchive = $this->insertDoneFlag($archiveTable, 'continentCode!=eur', '2026-03-10');

        $update = new Updates_6_1_0_b3();
        self::assertSame(
            ["./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$idSegment"],
            array_map('strval', $update->getMigrations(new Updater()))
        );

        $update->doUpdate(new Updater());

        self::assertSame([], (new ReArchiveList())->getAll());
        self::assertEquals(
            ArchiveWriter::DONE_INVALIDATED,
            Db::fetchOne("SELECT `value` FROM `$archiveTable` WHERE idarchive = ?", [$idArchive])
        );
        self::assertEquals(0, Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('archive_invalidations')));
    }

    public function testASegmentNoLongerValidIsSkipped(): void
    {
        $this->createSegment('continentCode!=eur;segmentOfARemovedPlugin==x', 0);
        $this->createSegment('continentCode!=ams', 0);

        (new Updates_6_1_0_b3())->doUpdate(new Updater());

        self::assertSame(['continentCode!=ams'], array_column($this->getReArchiveEntries(), 'segment'));
    }

    public function testASegmentOfADeletedSiteIsSkipped(): void
    {
        // segments of a site deleted before Matomo 4 were left in place
        $this->createSegment('continentCode!=eur', 99);
        $notAsia = $this->createSegment('continentCode!=asi', 2);

        self::assertSame(
            ["./console core:invalidate-report-data --sites=2 --dates=2026-03-01,today --segment=$notAsia"],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
    }

    public function testASegmentOfEverySiteValidOnlyOnSomeSitesIsRearchivedOnEachOfThem(): void
    {
        Fixture::createWebsite('2015-01-01 00:00:00');
        CustomDimensionsAPI::getInstance()->configureNewCustomDimension(1, 'Plan', 'visit', true);
        CustomDimensionsAPI::getInstance()->configureNewCustomDimension(3, 'Plan', 'visit', true);
        $notEuropePremium = $this->createSegment('continentCode!=eur;dimension1==premium', 0);

        $update = new Updates_6_1_0_b3();
        // a command for all sites would fail, as the custom dimension is only a segment in the context of a site
        self::assertSame(
            [
                "./console core:invalidate-report-data --sites=1 --dates=2026-03-01,today --segment=$notEuropePremium\n"
                . "./console core:invalidate-report-data --sites=3 --dates=2026-03-01,today --segment=$notEuropePremium",
            ],
            array_map('strval', $update->getMigrations(new Updater()))
        );

        $update->doUpdate(new Updater());

        self::assertSame([[1], [3]], array_column($this->getReArchiveEntries(), 'idSites'));
    }

    public function testASegmentCoreArchiveGetsFromTheConfigIsRearchived(): void
    {
        $notEurope = $this->createSegment('continentCode!=eur', 0);
        Config::getInstance()->Segments = ['Segments' => ['continentCode!=eur', 'continentCode!=asi', 'browserCode==ff']];

        $update = new Updates_6_1_0_b3();
        // the saved copy of a segment of the config is rearchived once
        self::assertSame(
            [
                "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notEurope",
                "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment='continentCode!=asi'",
            ],
            array_map('strval', $update->getMigrations(new Updater()))
        );

        $update->doUpdate(new Updater());

        self::assertSame(['continentCode!=eur', 'continentCode!=asi'], array_column($this->getReArchiveEntries(), 'segment'));
    }

    public function testASegmentAddedByAPluginIsRearchived(): void
    {
        Piwik::addAction('Segments.getKnownSegmentsToArchiveAllSites', function (&$segments) {
            $segments[] = 'continentCode!=oce';
        });

        self::assertSame(
            ["./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment='continentCode!=oce'"],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
    }

    public function testThePluginSegmentsReadBeforeAPluginFailsAreStillRearchived(): void
    {
        $notEurope = $this->createSegment('continentCode!=eur', 0);
        Piwik::addAction('Segments.getKnownSegmentsToArchiveAllSites', function (&$segments) {
            $segments[] = 'continentCode!=oce';
        });
        Piwik::addAction('Segments.getKnownSegmentsToArchiveAllSites', function () {
            throw new \Exception('pending update');
        });

        self::assertSame(
            [
                "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notEurope",
                "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment='continentCode!=oce'",
            ],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
        self::assertTrue($this->logger->hasRecordThatPasses(function (array $record) {
            return str_contains($record['message'], 'could not all be read from the plugins')
                && $record['context']['exception'] === 'pending update'
                && str_starts_with($record['context']['thrownAt'], 'Exception in ' . __FILE__ . ':');
        }, LogLevel::WARNING));
    }

    public function testASegmentOfTheConfigSetWithoutBracketsIsRearchived(): void
    {
        Config::getInstance()->Segments = ['Segments' => 'continentCode!=eur'];

        self::assertSame(
            ["./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment='continentCode!=eur'"],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
    }

    public function testTheSegmentsOfTheConfigAreRearchivedWhenAPluginReplacesTheList(): void
    {
        Config::getInstance()->Segments = ['Segments' => ['continentCode!=eur']];
        Piwik::addAction('Segments.getKnownSegmentsToArchiveAllSites', function (&$segments) {
            $segments = null;
        });

        self::assertSame(
            ["./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment='continentCode!=eur'"],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
        self::assertTrue($this->logger->hasRecordThatContains('A plugin replaced the segments to archive', LogLevel::WARNING));
    }

    public function testASegmentAPluginAddsForASiteIsRearchivedOnThatSite(): void
    {
        Piwik::addAction('Segments.getKnownSegmentsToArchiveForSite', function (&$segments, $idSite) {
            if ($idSite == 2) {
                $segments[] = 'continentCode!=eur';
            }
        });

        self::assertSame(
            ["./console core:invalidate-report-data --sites=2 --dates=2026-03-01,today --segment='continentCode!=eur'"],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
    }

    public function testASegmentAPluginAddsForASiteIsRearchivedOnceWhenSavedForEverySite(): void
    {
        $notEurope = $this->createSegment('continentCode!=eur', 0);
        Piwik::addAction('Segments.getKnownSegmentsToArchiveForSite', function (&$segments, $idSite) {
            if ($idSite == 2) {
                $segments[] = 'continentCode!=eur';
            }
        });

        self::assertSame(
            ["./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notEurope"],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
    }

    public function testASegmentAPluginAddsForASiteAndSavedNotAutoArchivedIsRearchived(): void
    {
        $notEurope = $this->createSegment('continentCode!=eur', 2, 0, $autoArchive = 0);
        Piwik::addAction('Segments.getKnownSegmentsToArchiveForSite', function (&$segments, $idSite) {
            if ($idSite == 2) {
                $segments[] = 'continentCode!=eur';
            }
        });

        $update = new Updates_6_1_0_b3();
        self::assertSame(
            ["./console core:invalidate-report-data --sites=2 --dates=2026-03-01,today --segment=$notEurope"],
            array_map('strval', $update->getMigrations(new Updater()))
        );

        $update->doUpdate(new Updater());

        // core:archive archives the copy of the plugin, so it is rearchived, not only invalidated
        self::assertSame([[2]], array_column($this->getReArchiveEntries(), 'idSites'));
    }

    public function testAPluginFailingForEverySiteIsLoggedOnce(): void
    {
        Piwik::addAction('Segments.getKnownSegmentsToArchiveForSite', function (&$segments, $idSite) {
            $segments[] = 'continentCode!=oce';
            throw new \Exception("pending update of site $idSite");
        });

        self::assertSame(
            [
                "./console core:invalidate-report-data --sites=1 --dates=2026-03-01,today --segment='continentCode!=oce'",
                "./console core:invalidate-report-data --sites=2 --dates=2026-03-01,today --segment='continentCode!=oce'",
            ],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
        self::assertCount(1, $this->logger->recordsByLevel[LogLevel::WARNING]);
        self::assertTrue($this->logger->hasRecordThatPasses(function (array $record) {
            return $record['context']['idSites'] === '1,2' && $record['context']['exception'] === 'pending update of site 1';
        }, LogLevel::WARNING));
    }

    public function testPluginsFailingInDifferentPlacesAreLoggedOncePerPlace(): void
    {
        Piwik::addAction('Segments.getKnownSegmentsToArchiveForSite', function (&$segments, $idSite) {
            if ($idSite == 1) {
                throw new \Exception('pending update');
            }
            throw new \Exception('unknown site');
        });

        (new Updates_6_1_0_b3())->getMigrations(new Updater());

        $contexts = array_column($this->logger->recordsByLevel[LogLevel::WARNING], 'context');
        self::assertSame(['1', '2'], array_column($contexts, 'idSites'));
        self::assertSame(['pending update', 'unknown site'], array_column($contexts, 'exception'));
        foreach ($contexts as $context) {
            self::assertStringStartsWith('Exception in ' . __FILE__ . ':', $context['thrownAt']);
        }
        self::assertNotSame($contexts[0]['thrownAt'], $contexts[1]['thrownAt']);
    }

    public function testAFailureIsPlacedAtTheListenerItWentThrough(): void
    {
        $plugins = realpath(PIWIK_INCLUDE_PATH) . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR;
        $update = realpath(PIWIK_INCLUDE_PATH . '/core/Updates/6.1.0-b3.php');
        $getThrownAtFromFrames = new \ReflectionMethod(Updates_6_1_0_b3::class, 'getThrownAtFromFrames');
        $getThrownAtFromFrames->setAccessible(true);

        // thrown by the database, through a plugin called by the listener, before the update and CoreUpdater
        $thrownAt = $getThrownAtFromFrames->invoke(new Updates_6_1_0_b3(), 'Exception', [
            ['file' => '/var/www/libs/Zend/Db/Statement/Pdo.php', 'line' => 236],
            ['file' => $plugins . 'SitesManager/Model.php', 'line' => 10],
            ['file' => $plugins . 'MyPlugin/MyPlugin.php', 'line' => 20],
            ['file' => realpath(PIWIK_INCLUDE_PATH . '/core/EventDispatcher.php'), 'line' => 30],
            ['file' => $update, 'line' => 40],
            ['file' => $plugins . 'CoreUpdater/Commands/Update.php', 'line' => 50],
        ]);
        self::assertSame('Exception in ' . $plugins . 'MyPlugin/MyPlugin.php:20, thrown at /var/www/libs/Zend/Db/Statement/Pdo.php:236', $thrownAt);

        // a listener outside the plugins, eg. in the config
        $thrownAt = $getThrownAtFromFrames->invoke(new Updates_6_1_0_b3(), 'Exception', [
            ['file' => '/var/www/config/global.php', 'line' => 5],
            ['file' => $update, 'line' => 40],
            ['file' => $plugins . 'CoreUpdater/Commands/Update.php', 'line' => 50],
        ]);
        self::assertSame('Exception in /var/www/config/global.php:5', $thrownAt);
    }

    public function testAPluginReplacingTheListOfASiteAndThrowingIsLoggedAsReplacingIt(): void
    {
        Piwik::addAction('Segments.getKnownSegmentsToArchiveForSite', function (&$segments, $idSite) {
            if ($idSite == 2) {
                $segments = 'continentCode!=eur';
                throw new \Exception('pending update');
            }
        });

        (new Updates_6_1_0_b3())->getMigrations(new Updater());

        self::assertSame([['idSites' => '2']], array_column($this->logger->recordsByLevel[LogLevel::WARNING], 'context'));
    }

    public function testAPluginReplacingTheListOfEverySiteAndThrowingIsLoggedAsReplacingIt(): void
    {
        Piwik::addAction('Segments.getKnownSegmentsToArchiveAllSites', function (&$segments) {
            $segments = 'continentCode!=eur';
            throw new \Exception('pending update');
        });

        (new Updates_6_1_0_b3())->getMigrations(new Updater());

        $warnings = $this->logger->recordsByLevel[LogLevel::WARNING];
        self::assertCount(1, $warnings);
        self::assertStringContainsString('A plugin replaced the segments to archive for every site', $warnings[0]['message']);
    }

    public function testThePluginSegmentsOfOtherSitesAreRearchivedWhenAPluginReplacesTheListOfASite(): void
    {
        Piwik::addAction('Segments.getKnownSegmentsToArchiveForSite', function (&$segments, $idSite) {
            if ($idSite == 2) {
                $segments = null;
            } else {
                $segments[] = 'continentCode!=eur';
            }
        });

        self::assertSame(
            ["./console core:invalidate-report-data --sites=1 --dates=2026-03-01,today --segment='continentCode!=eur'"],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
        self::assertTrue($this->logger->hasRecordThatPasses(function (array $record) {
            return str_contains($record['message'], 'A plugin replaced the segments to archive for sites')
                && $record['context'] === ['idSites' => '2'];
        }, LogLevel::WARNING));
        self::assertCount(1, $this->logger->recordsByLevel[LogLevel::WARNING]);
    }

    public function testASegmentAPluginAddsThatIsNotAStringIsSkipped(): void
    {
        Piwik::addAction('Segments.getKnownSegmentsToArchiveAllSites', function (&$segments) {
            $segments[] = ['continentCode!=eur'];
            $segments[] = 'continentCode!=oce';
        });

        self::assertSame(
            ["./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment='continentCode!=oce'"],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
    }

    public function testASegmentAddedByAPluginAndSavedLaterIsRearchivedFromTheStartOfTheMonth(): void
    {
        Config::getInstance()->General['process_new_segments_from'] = 'segment_creation_time';
        $notEurope = $this->createSegment('continentCode!=eur', 0, 0, 1, '2026-03-10 00:00:00');
        Piwik::addAction('Segments.getKnownSegmentsToArchiveAllSites', function (&$segments) {
            $segments[] = 'continentCode!=eur';
        });

        // core:archive archived the copy of the plugin before the segment was saved
        self::assertSame(
            ["./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notEurope"],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
    }

    public function testASegmentAddedByAPluginAndSavedNotAutoArchivedIsRearchived(): void
    {
        $notEurope = $this->createSegment('continentCode!=eur', 0, 0, $autoArchive = 0);
        Piwik::addAction('Segments.getKnownSegmentsToArchiveAllSites', function (&$segments) {
            $segments[] = 'continentCode!=eur';
        });

        $update = new Updates_6_1_0_b3();
        self::assertSame(
            ["./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notEurope"],
            array_map('strval', $update->getMigrations(new Updater()))
        );

        $update->doUpdate(new Updater());

        // core:archive archives the copy of the plugin, so it is rearchived, not only invalidated
        self::assertSame(['continentCode!=eur'], array_column($this->getReArchiveEntries(), 'segment'));
    }

    public function testASegmentNotAutoArchivedIsRearchivedWhenCoreArchiveArchivesEverySegment(): void
    {
        // without browser archiving, core:archive archives every segment
        Rules::setBrowserTriggerArchiving(false);
        Config::getInstance()->General['browser_archiving_disabled_enforce'] = 1;
        $this->createSegment('continentCode!=eur', 0, 0, $autoArchive = 0);

        (new Updates_6_1_0_b3())->doUpdate(new Updater());

        self::assertSame(['continentCode!=eur'], array_column($this->getReArchiveEntries(), 'segment'));
    }

    public function testASegmentSavedForASiteAndForEverySiteIsRearchivedOnce(): void
    {
        $notEurope = $this->createSegment('continentCode!=eur', 0);
        $this->createSegment('continentCode!=eur', 2);

        self::assertSame(
            ["./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notEurope"],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
    }

    public function testASegmentSavedForASiteEarlierThanForEverySiteIsRearchivedOnBoth(): void
    {
        Config::getInstance()->General['process_new_segments_from'] = 'segment_creation_time';
        $ofSite2 = $this->createSegment('continentCode!=eur', 2, 0, 1, '2026-03-05 00:00:00');
        $ofEverySite = $this->createSegment('continentCode!=eur', 0, 0, 1, '2026-03-10 00:00:00');

        self::assertSame(
            [
                "./console core:invalidate-report-data --sites=2 --dates=2026-03-05,today --segment=$ofSite2",
                "./console core:invalidate-report-data --sites=all --dates=2026-03-10,today --segment=$ofEverySite",
            ],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
    }

    public function testASegmentAutoArchivedForASiteIsRearchivedWhenOnlyInvalidatedForEverySite(): void
    {
        $this->createSegment('continentCode!=eur', 0, 0, $autoArchive = 0);
        $this->createSegment('continentCode!=eur', 2);

        (new Updates_6_1_0_b3())->doUpdate(new Updater());

        self::assertSame([[2]], array_column($this->getReArchiveEntries(), 'idSites'));
    }

    public function testASegmentOfTheConfigSavedLaterIsRearchivedFromTheStartOfTheMonth(): void
    {
        Config::getInstance()->General['process_new_segments_from'] = 'segment_creation_time';
        $notEurope = $this->createSegment('continentCode!=eur', 0, 0, $autoArchive = 0, '2026-03-10 00:00:00');
        Config::getInstance()->Segments = ['Segments' => ['continentCode!=eur']];

        // core:archive archived the segment of the config before it was saved, and archives it whatever auto_archive
        self::assertSame(
            ["./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notEurope"],
            array_map('strval', (new Updates_6_1_0_b3())->getMigrations(new Updater()))
        );
    }

    public function testOnlyTheCommandsAreListedWhenRearchivingIsTurnedOff(): void
    {
        Config::getInstance()->General['rearchive_reports_in_past_last_n_months'] = 0;
        $notEurope = $this->createSegment('continentCode!=eur', 0);
        $notAsia = $this->createSegment('continentCode!=asi', 0, 0, $autoArchive = 0);
        $archiveTable = ArchiveTableCreator::getNumericTable(Date::factory('2026-03-10'), true);
        $idArchive = $this->insertDoneFlag($archiveTable, 'continentCode!=asi', '2026-03-10');

        $update = new Updates_6_1_0_b3();
        self::assertSame(
            [
                "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notEurope",
                "./console core:invalidate-report-data --sites=all --dates=2026-03-01,today --segment=$notAsia",
            ],
            array_map('strval', $update->getMigrations(new Updater()))
        );

        $update->doUpdate(new Updater());

        self::assertSame([], (new ReArchiveList())->getAll());
        self::assertEquals(
            ArchiveWriter::DONE_OK,
            Db::fetchOne("SELECT `value` FROM `$archiveTable` WHERE idarchive = ?", [$idArchive])
        );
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

    private function insertDoneFlag(string $archiveTable, string $definition, string $date): int
    {
        $idArchive = (int) (new ArchiveModel())->allocateNewArchiveId($archiveTable);
        Db::query(
            "INSERT INTO `$archiveTable` (idarchive, idsite, date1, date2, period, ts_archived, name, value) VALUES (?, 1, ?, ?, 1, NOW(), ?, ?)",
            [$idArchive, $date, $date, 'done' . (new Segment($definition, []))->getHash(), ArchiveWriter::DONE_OK]
        );

        return $idArchive;
    }
}
