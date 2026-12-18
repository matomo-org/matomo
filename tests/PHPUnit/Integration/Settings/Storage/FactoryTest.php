<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Integration\Settings\Storage;

use Piwik\Settings\FieldConfig;
use Piwik\Settings\Storage\Backend\Cache;
use Piwik\Settings\Storage\Backend\NullBackend;
use Piwik\Settings\Storage\Backend\SitesTable;
use Piwik\Settings\Storage\Backend\MeasurableSettingsTable;
use Piwik\Settings\Storage\Backend\PluginSettingsTable;
use Piwik\Settings\Storage\Storage;
use Piwik\Settings\Storage\Factory;
use Piwik\SettingsServer;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group Tracker
 * @group Handler
 * @group Visit
 * @group Factory
 * @group FactoryTest
 */
class FactoryTest extends IntegrationTestCase
{
    /**
     * @var Factory
     */
    private $factory;

    public function setUp(): void
    {
        parent::setUp();
        $this->factory = new Factory();
    }

    public function testGetPluginStorageShouldReturnStorageWithPluginBackend()
    {
        $storage = $this->factory->getPluginStorage('PluginName', $login = 'user5');
        $this->assertInstanceOf(Storage::class, $storage);

        $backend = $storage->getBackend();
        $this->assertInstanceOf(PluginSettingsTable::class, $backend);
        $this->assertSame('PluginSettings_PluginName_User_user5', $backend->getStorageId());
    }

    public function testGetPluginStorageShouldDecorateWithCacheBackendInTrackerMode()
    {
        SettingsServer::setIsTrackerApiRequest();
        $storage = $this->factory->getPluginStorage('pluginName', 'userlogin');
        SettingsServer::setIsNotTrackerApiRequest();

        $this->assertInstanceOf(Cache::class, $storage->getBackend());
    }

    public function testGetMeasurableSettingsStorageShouldReturnStorageWithMeasurableSettingsBackend()
    {
        $storage = $this->factory->getMeasurableSettingsStorage($idSite = 4, 'PluginNameFoo');
        $this->assertInstanceOf(Storage::class, $storage);

        $backend = $storage->getBackend();
        $this->assertInstanceOf(MeasurableSettingsTable::class, $backend);
        $this->assertSame('MeasurableSettings_4_PluginNameFoo', $backend->getStorageId());
    }

    public function testGetMeasurableSettingsStorageShouldDecorateWithCacheBackendInTrackerMode()
    {
        SettingsServer::setIsTrackerApiRequest();
        $storage = $this->factory->getMeasurableSettingsStorage($idSite = 4, 'PluginNameFoo');
        SettingsServer::setIsNotTrackerApiRequest();

        $this->assertInstanceOf(Cache::class, $storage->getBackend());
    }

    public function testGetMeasurableSettingsStorageShouldReturnNonPersistentStorageWhenEmptySiteIsGiven()
    {
        $storage = $this->factory->getMeasurableSettingsStorage($idSite = 0, 'PluginNameFoo');
        $this->assertInstanceOf(Storage::class, $storage);

        $backend = $storage->getBackend();
        $this->assertInstanceOf(NullBackend::class, $backend);
        $this->assertSame('measurableSettings0#PluginNameFoo#nonpersistent', $backend->getStorageId());
    }

    public function testGetSitesTableShouldReturnStorageWithSitesTableBackend()
    {
        $storage = $this->factory->getSitesTable($idSite = 3);
        $this->assertInstanceOf(Storage::class, $storage);

        $backend = $storage->getBackend();
        $this->assertInstanceOf(SitesTable::class, $backend);
        $this->assertSame('SitesTable_3', $backend->getStorageId());
    }

    public function testGetSitesTableShouldDecorateWithCacheBackendInTrackerMode()
    {
        SettingsServer::setIsTrackerApiRequest();
        $storage = $this->factory->getSitesTable($idSite = 3);
        SettingsServer::setIsNotTrackerApiRequest();

        $this->assertInstanceOf(Cache::class, $storage->getBackend());
    }

    public function testGetSitesTableShouldReturnNonPersistentStorageWhenEmptySiteIsGiven()
    {
        $storage = $this->factory->getSitesTable($idSite = 0);
        $this->assertInstanceOf(Storage::class, $storage);

        $backend = $storage->getBackend();
        $this->assertInstanceOf(NullBackend::class, $backend);
        $this->assertSame('sitesTable#0#nonpersistent', $backend->getStorageId());
    }

    public function testGetNonPersistentStorageShouldReturnStorageWithNullBackend()
    {
        $storage = $this->factory->getNonPersistentStorage('myKey');
        $this->assertInstanceOf(Storage::class, $storage);

        $backend = $storage->getBackend();
        $this->assertInstanceOf(NullBackend::class, $backend);
        $this->assertSame('myKey', $backend->getStorageId());
    }

    public function testGetNonPersistentStorageShouldNotDecorateWithCacheBackendInTrackerMode()
    {
        SettingsServer::setIsTrackerApiRequest();
        $storage = $this->factory->getNonPersistentStorage('anykey');
        SettingsServer::setIsNotTrackerApiRequest();

        $this->assertInstanceOf(NullBackend::class, $storage->getBackend());
    }

    public function testGetNonPersistentStorageShouldNotUseCache()
    {
        $storage = $this->factory->getNonPersistentStorage('myKey');
        $storage->setValue('mytest', 'myval');

        $storage = $this->factory->getNonPersistentStorage('myKey');
        $this->assertSame('', $storage->getValue('mytest', $default = '', FieldConfig::TYPE_STRING));
    }

    public function testMakeStorageReturnsStorageWithGivenBackend()
    {
        $backend = new NullBackend('test');
        $storage = $this->factory->makeStorage($backend);

        $this->assertInstanceOf(Storage::class, $storage);

        $this->assertSame($backend, $storage->getBackend());
    }
}
