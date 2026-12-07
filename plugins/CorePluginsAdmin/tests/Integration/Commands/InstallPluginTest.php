<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CorePluginsAdmin\tests\Integration\Commands;

use PHPUnit\Framework\MockObject\MockObject;
use Piwik\Application\Kernel\PluginList;
use Piwik\Container\StaticContainer;
use Piwik\Plugin\Manager;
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

    /**
     * @var Manager
     */
    private $originalPluginManager;

    /**
     * @var PluginInstaller
     */
    private $originalPluginInstaller;

    public function setUp(): void
    {
        parent::setUp();

        $this->originalPluginManager = StaticContainer::get(Manager::class);
        $this->originalPluginInstaller = StaticContainer::get(PluginInstaller::class);

        $this->pluginInstaller = $this->createMock(PluginInstaller::class);
        StaticContainer::getContainer()->set(PluginInstaller::class, $this->pluginInstaller);
    }

    public function tearDown(): void
    {
        StaticContainer::getContainer()->set(Manager::class, $this->originalPluginManager);
        StaticContainer::getContainer()->set(PluginInstaller::class, $this->originalPluginInstaller);

        parent::tearDown();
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

        self::assertSame(1, $result, $this->getCommandDisplayOutputErrorMessage());

        $display = $this->applicationTester->getDisplay();
        self::assertStringContainsString('Unable to install or update plugin FirstPlugin.', $display);
        self::assertStringContainsString('Unable to install or update plugin SecondPlugin.', $display);
    }

    public function testSuccessfulInstallFollowedByFailingInstallReturnsFailureExitCode(): void
    {
        // The console still needs a working plugin manager to load the activated plugins and their
        // commands, so only the calls made for the installed plugin are intercepted: nothing gets
        // loaded, installed or activated by this test.
        $pluginManager = new class (StaticContainer::get(PluginList::class)) extends Manager {
            /**
             * @var list<string>
             */
            public $interceptedLoads = [];

            /**
             * @var int
             */
            public $installLoadedPluginsCalls = 0;

            public function loadPlugin($pluginName)
            {
                if ($pluginName === 'FirstPlugin') {
                    $this->interceptedLoads[] = $pluginName;
                    return null;
                }

                return parent::loadPlugin($pluginName);
            }

            public function installLoadedPlugins(): void
            {
                $this->installLoadedPluginsCalls++;
            }
        };
        StaticContainer::getContainer()->set(Manager::class, $pluginManager);

        $this->pluginInstaller->expects(self::exactly(2))
            ->method('installOrUpdatePluginFromMarketplace')
            ->willReturnCallback(function (string $pluginName): void {
                if ($pluginName === 'SecondPlugin') {
                    throw new PluginInstallerException('There was an error reading the response from the Marketplace.');
                }
            });

        $result = $this->applicationTester->run([
            'command' => 'plugin:install-or-update',
            'plugin' => ['FirstPlugin', 'SecondPlugin'],
        ]);

        self::assertSame(1, $result, $this->getCommandDisplayOutputErrorMessage());

        $display = $this->applicationTester->getDisplay();
        self::assertStringContainsString('Installed or updated plugin FirstPlugin', $display);
        self::assertStringContainsString('Unable to install or update plugin SecondPlugin.', $display);
        self::assertSame(['FirstPlugin'], $pluginManager->interceptedLoads);
        self::assertSame(1, $pluginManager->installLoadedPluginsCalls);
    }
}
