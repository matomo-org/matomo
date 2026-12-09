<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CorePluginsAdmin\tests\Integration;

use Piwik\Plugins\CorePluginsAdmin\PluginInstaller;
use Piwik\Plugins\CorePluginsAdmin\PluginInstallerException;
use Piwik\Plugins\Marketplace\Api\Client;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group CorePluginsAdmin
 * @group PluginInstallerTest
 * @group Plugins
 */
class PluginInstallerTest extends IntegrationTestCase
{
    public function testInstallOrUpdatePluginFromMarketplaceThrowsWhenDownloadFails(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('getPluginInfo')->willReturn(['name' => 'ExamplePlugin']);
        $client->method('download')->willReturn(false);

        $this->expectException(PluginInstallerException::class);
        $this->expectExceptionMessage('Failed to download plugin.');

        (new PluginInstaller($client))->installOrUpdatePluginFromMarketplace('ExamplePlugin');
    }
}
