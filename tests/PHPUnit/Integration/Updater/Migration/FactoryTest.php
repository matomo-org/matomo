<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\Updater\Migration;

use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Updater\Migration;
use Piwik\Updater\Migration\Db\Factory as DbFactory;
use Piwik\Updater\Migration\Plugin\Factory as PluginFactory;
use Piwik\Updater\Migration\Config\Factory as ConfigFactory;

/**
 * @group Core
 * @group Updater
 * @group Migration
 */
class FactoryTest extends IntegrationTestCase
{
    /**
     * @var Migration\Factory
     */
    private $factory;

    public function setUp(): void
    {
        parent::setUp();

        $this->factory = new Migration\Factory(new DbFactory(), new PluginFactory(), new ConfigFactory());
    }

    public function testDbHoldsDatabaseFactory()
    {
        $this->assertInstanceOf(DbFactory::class, $this->factory->db);
    }

    public function testPluginHoldsPluginFactory()
    {
        $this->assertInstanceOf(PluginFactory::class, $this->factory->plugin);
    }

    public function testPluginHoldsConfigFactory()
    {
        $this->assertInstanceOf(ConfigFactory::class, $this->factory->config);
    }
}
