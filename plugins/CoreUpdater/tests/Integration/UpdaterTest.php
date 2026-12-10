<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CoreUpdater\tests\Integration;

use Piwik\Container\StaticContainer;
use Piwik\Filesystem;
use Piwik\Option;
use Piwik\Plugin\ReleaseChannels;
use Piwik\Plugins\CoreUpdater\Updater;
use Piwik\Plugins\CoreUpdater\UpdaterException;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Translation\Translator;

/**
 * @group CoreUpdater
 * @group Plugins
 */
class UpdaterTest extends IntegrationTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        Fixture::loadAllTranslations();
    }

    public function tearDown(): void
    {
        Fixture::resetTranslations();

        parent::tearDown();
    }

    public function testUpdatePiwikRemovesTheDecompressedArchiveWhenTheUpdateFails()
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('needs the zip extension to build the archive');
        }

        /** @var string $tmpPath */
        $tmpPath = StaticContainer::get('path.tmp');
        $latestPath = $tmpPath . Updater::PATH_TO_EXTRACT_LATEST_VERSION;
        $previousExtractions = [$latestPath . 'matomo', $latestPath . 'piwik', $latestPath . 'release-updatertestold'];
        foreach ($previousExtractions as $previousExtraction) {
            Filesystem::mkdir($previousExtraction);
            file_put_contents($previousExtraction . '/index.php', '<?php');
            touch($previousExtraction, time() - 7200);
        }
        // an extraction another update may still be copying from
        $runningExtraction = $latestPath . 'release-updatertestrunning';
        Filesystem::mkdir($runningExtraction);
        $otherDirectories = array_values(array_diff($this->getDirectories($latestPath), $previousExtractions));

        // an archive without the files every release contains
        $archiveFile = $latestPath . 'updatertest.zip';
        $zip = new \ZipArchive();
        $zip->open($archiveFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('matomo/config/global.ini.php', '');
        $zip->close();

        Option::set(Updater::OPTION_LATEST_VERSION, '99.0.0');

        $updater = new class (
            StaticContainer::get('Piwik\Translation\Translator'),
            StaticContainer::get('Piwik\Plugin\ReleaseChannels'),
            $tmpPath,
            $archiveFile
        ) extends Updater {
            /**
             * @var string
             */
            private $archiveFile;

            public function __construct(
                Translator $translator,
                ReleaseChannels $releaseChannels,
                string $tmpPath,
                string $archiveFile
            ) {
                parent::__construct($translator, $releaseChannels, $tmpPath);
                $this->archiveFile = $archiveFile;
            }

            /**
             * @param string $version
             * @param string $url
             * @return string
             */
            protected function downloadArchive($version, $url)
            {
                return $this->archiveFile;
            }
        };

        try {
            $updater->updatePiwik();
            self::fail('The update should have failed');
        } catch (UpdaterException $e) {
            self::assertStringContainsString('/index.php', $e->getMessage());
        } finally {
            @unlink($archiveFile);
        }

        // earlier extractions and the one of this update are gone, nothing else is touched
        self::assertSame($otherDirectories, $this->getDirectories($latestPath));
        self::assertDirectoryExists($runningExtraction);
        Filesystem::unlinkRecursive($runningExtraction, true);
    }

    /**
     * @return string[]
     */
    private function getDirectories(string $path): array
    {
        $directories = glob($path . '*', GLOB_ONLYDIR) ?: [];
        sort($directories);

        return $directories;
    }
}
