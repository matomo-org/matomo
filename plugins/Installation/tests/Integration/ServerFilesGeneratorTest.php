<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Installation\tests\Integration;

use Piwik\Plugins\Installation\ServerFilesGenerator;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group Installation
 * @group Plugins
 */
class ServerFilesGeneratorTest extends IntegrationTestCase
{
    public function testCreateHtAccessFilesAllowsTheWebCronScriptAfterDenyingEverythingInMisc(): void
    {
        $file = PIWIK_INCLUDE_PATH . '/misc/.htaccess';
        @unlink($file);

        ServerFilesGenerator::createHtAccessFiles();

        $this->assertFileExists($file);

        $content = (string) file_get_contents($file);
        $denyAllAt = strpos($content, '<Files "*">');
        $allowWebCronAt = strpos($content, '<Files "archive.php">');

        $this->assertNotFalse($denyAllAt);
        $this->assertNotFalse($allowWebCronAt);
        $this->assertGreaterThan($denyAllAt, $allowWebCronAt);
        $this->assertStringContainsString('Require all granted', substr($content, $allowWebCronAt));
    }
}
