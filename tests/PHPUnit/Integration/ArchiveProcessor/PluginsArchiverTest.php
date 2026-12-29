<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\Archive;

use Piwik\ArchiveProcessor;
use Piwik\ArchiveProcessor\PluginsArchiver;
use Piwik\Piwik;
use Piwik\Plugins\Actions\RecordBuilders\Hits;
use Piwik\Segment;
use Piwik\Site;
use Piwik\ArchiveProcessor\Parameters;
use Piwik\Plugin\Archiver;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Period\Factory as PeriodFactory;
use Piwik\Tracker\Db\DbException;

class CustomArchiver extends Archiver
{
    public function aggregateDayReport()
    {
        throw new DbException('Failed query foo bar', 42);
    }

    public function aggregateMultipleReports()
    {
        throw new DbException('Failed query foo bar baz', 43);
    }
}

class CustomPluginsArchiver extends PluginsArchiver
{
    protected static function getPluginArchivers()
    {
        return array(
            'MyPluginName' => 'Piwik\Tests\Integration\Archive\CustomArchiver',
        );
    }
}

class CallbackRecordBuilder extends ArchiveProcessor\RecordBuilder
{
    /**
     * @var callable
     */
    private $onAggregate;

    public function __construct(callable $onAggregate)
    {
        parent::__construct();
        $this->onAggregate = $onAggregate;
    }

    public function getRecordMetadata(ArchiveProcessor $archiveProcessor): array
    {
        return [];
    }

    protected function aggregate(ArchiveProcessor $archiveProcessor): array
    {
        ($this->onAggregate)($archiveProcessor);
        return [];
    }
}

/**
 * @group PluginsArchiver
 * @group PluginsArchiverTest
 * @group Core
 */
class PluginsArchiverTest extends IntegrationTestCase
{
    /**
     * @var PluginsArchiver
     */
    private $pluginsArchiver;

    public function setUp(): void
    {
        parent::setUp();

        Fixture::createWebsite('2015-01-01 00:00:00');
        Fixture::createWebsite('2015-01-01 00:00:00');
        Fixture::createWebsite('2015-01-01 00:00:00');

        $this->pluginsArchiver = new CustomPluginsArchiver($this->createArchiveProcessorParameters());
    }

    private function createArchiveProcessorParameters(int $idSite = 1)
    {
        $oPeriod = PeriodFactory::makePeriodFromQueryParams('UTC', 'day', '2015-01-01');

        $segment = new Segment('', [$idSite]);
        $params  = new Parameters(new Site($idSite), $oPeriod, $segment);

        return $params;
    }

    public function testPurgeOutdatedArchivesPurgesCorrectTemporaryArchivesWhileKeepingNewerTemporaryArchivesWithBrowserTriggeringEnabled()
    {
        $this->expectException(\Piwik\ArchiveProcessor\PluginsArchiverException::class);
        $this->expectExceptionCode(42);
        $this->expectExceptionMessage('Failed query foo bar - in plugin MyPluginName');

        $this->pluginsArchiver->callAggregateAllPlugins(1, 1);
    }

    public function testArchiveMultipleSites()
    {
        self::expectNotToPerformAssertions();

        Piwik::addAction('ArchiveProcessor.Parameters.getIdSites', function (&$idSites, $period): void {
            if (count($idSites) === 1 && reset($idSites) === 1) {
                $idSites = array(2,3);
            }
        });

        Piwik::addAction('ArchiveProcessor.shouldAggregateFromRawData', function (&$shouldAggregateRawData, Parameters $params): void {
            // needed as by default we would only aggregate for single site
            if ($params->isDayArchive()) {
                $shouldAggregateRawData = true;
            }
        });

        $this->pluginsArchiver = new PluginsArchiver($this->createArchiveProcessorParameters());
        $this->pluginsArchiver->callAggregateCoreMetrics();
        $this->pluginsArchiver->callAggregateAllPlugins(1, 1, $forceArchivingWithoutVisits = true);
    }

    public function testFilterRecordBuildersReplacementOnlyAppliesToTheArchiveBeingBuilt()
    {
        $idSitesFilteredWithCoreBuilder = [];
        $idSitesBuiltByStub = [];
        Piwik::addAction('Archiver.filterRecordBuilders', function (&$recordBuilders, ArchiveProcessor $archiveProcessor) use (&$idSitesFilteredWithCoreBuilder, &$idSitesBuiltByStub): void {
            $idSite = (int) $archiveProcessor->getParams()->getSite()->getId();
            foreach ($recordBuilders as $index => $recordBuilder) {
                if ($recordBuilder instanceof Hits) {
                    $idSitesFilteredWithCoreBuilder[] = $idSite;
                    if ($idSite === 2) {
                        $recordBuilders[$index] = new CallbackRecordBuilder(function (ArchiveProcessor $processor) use (&$idSitesBuiltByStub): void {
                            $idSitesBuiltByStub[] = (int) $processor->getParams()->getSite()->getId();
                        });
                    }
                }
            }
        });

        // no cache flush in between, so both archives read the same cached RecordBuilders
        foreach ([2, 1] as $idSite) {
            $pluginsArchiver = new PluginsArchiver($this->createArchiveProcessorParameters($idSite));
            $pluginsArchiver->callAggregateAllPlugins(1, 1, $forceArchivingWithoutVisits = true);
        }

        $this->assertSame([2, 1], $idSitesFilteredWithCoreBuilder);
        $this->assertSame([2], $idSitesBuiltByStub);
    }
}
