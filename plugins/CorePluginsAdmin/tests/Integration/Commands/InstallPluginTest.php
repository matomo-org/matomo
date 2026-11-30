<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CorePluginsAdmin\tests\Integration\Commands;

use PHPUnit\Framework\MockObject\MockObject;
use Piwik\Container\StaticContainer;
use Piwik\Plugins\CorePluginsAdmin\PluginInstaller;
use Piwik\Plugins\CorePluginsAdmin\PluginInstallerException;
use Piwik\Tests\Framework\TestCase\ConsoleCommandTestCase;

/**
 * @group Plugins
 * @group CorePluginsAdmin
 * @group InstallPluginTest
 */
class InstallPluginTest extends ConsoleCommandTestCase
{
    /**
     * @var PluginInstaller&MockObject
     */
    private $pluginInstaller;

    public function setUp(): void
    {
        parent::setUp();

        $this->pluginInstaller = $this->createMock(PluginInstaller::class);
        StaticContainer::getContainer()->set(PluginInstaller::class, $this->pluginInstaller);
    }

    public function testFailingInstallReturnsNonZeroExitCodeAndStillTriesTheOtherPlugins(): void
    {
        $this->pluginInstaller->expects(self::exactly(2))
            ->method('installOrUpdatePluginFromMarketplace')
            ->willThrowException(new PluginInstallerException('There was an error reading the response from the Marketplace.'));

        $result = $this->applicationTester->run([
            'command' => 'plugin:install-or-update',
            'plugin' => ['FirstPlugin', 'SecondPlugin'],
        ]);

        self::assertNotSame(0, $result, $this->getCommandDisplayOutputErrorMessage());

        $display = $this->applicationTester->getDisplay();
        self::assertStringContainsString('Unable to install or update plugin FirstPlugin.', $display);
        self::assertStringContainsString('Unable to install or update plugin SecondPlugin.', $display);
    }
}
