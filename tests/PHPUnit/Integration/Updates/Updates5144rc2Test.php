<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Tests\Integration\Updates;

use Piwik\Container\StaticContainer;
use Piwik\Filesystem;
use Piwik\Plugins\Installation\ServerFilesGenerator;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Updater;
use Piwik\Updates\Updates_5_14_4_rc2;

require_once __DIR__ . '/../../../../core/Updates/5.14.4-rc2.php';

/**
 * @group Updates
 */
class Updates5144rc2Test extends IntegrationTestCase
{
    /**
     * @var string
     */
    private $latestPath;

    public function setUp(): void
    {
        parent::setUp();

        /** @var string $tmpPath */
        $tmpPath = StaticContainer::get('path.tmp');
        $this->latestPath = $tmpPath . '/latest/';
    }

    public function tearDown(): void
    {
        @chmod(PIWIK_INCLUDE_PATH . '/misc/.htaccess', 0644);
        ServerFilesGenerator::createHtAccessFiles();
        foreach (['matomo', 'piwik', 'updatetestlinktarget'] as $entry) {
            $path = $this->latestPath . $entry;
            if (is_link($path)) {
                unlink($path);
            } else {
                Filesystem::unlinkRecursive($path, true);
            }
        }

        parent::tearDown();
    }

    public function testRemovesOnlyLeftoverReleasesOlderThanAnHour(): void
    {
        $this->createRelease('matomo', time() - 7200);
        $this->createRelease('piwik', time() - 60);

        $this->runUpdate();

        $this->assertFalse(is_dir($this->latestPath . 'matomo'));
        $this->assertFileExists($this->latestPath . 'piwik/index.php');
    }

    public function testDoesNotFollowSymlinks(): void
    {
        $this->createRelease('updatetestlinktarget', time() - 7200);
        symlink($this->latestPath . 'updatetestlinktarget', $this->latestPath . 'matomo');

        $this->runUpdate();

        $this->assertTrue(is_link($this->latestPath . 'matomo'));
        $this->assertFileExists($this->latestPath . 'updatetestlinktarget/index.php');
    }

    public function testFailsWithAWarningWhenMiscHtAccessCannotBeUpdated(): void
    {
        $miscHtAccess = PIWIK_INCLUDE_PATH . '/misc/.htaccess';
        if (is_file(PIWIK_INCLUDE_PATH . '/misc/cron/.htaccess')) {
            $this->markTestSkipped('misc/cron/.htaccess still allows web cron in this checkout');
        }

        file_put_contents($miscHtAccess, "<Files \"*\">\nRequire all denied\n</Files>\n");
        chmod($miscHtAccess, 0444);
        if (is_writable($miscHtAccess)) {
            $this->markTestSkipped('needs a file the test process cannot write');
        }

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('core:create-security-files');

        $this->runUpdate();
    }

    private function createRelease(string $name, int $modifiedAt): void
    {
        $directory = $this->latestPath . $name;
        Filesystem::mkdir($directory);
        file_put_contents($directory . '/index.php', '<?php');
        touch($directory, $modifiedAt);
    }

    private function runUpdate(): void
    {
        /** @var Updates_5_14_4_rc2 $update */
        $update = StaticContainer::get(Updates_5_14_4_rc2::class);
        $update->doUpdate(new Updater());
    }
}
