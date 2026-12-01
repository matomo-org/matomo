<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\UsersManager\tests\Integration;

use Piwik\Access;
use Piwik\Container\StaticContainer;
use Piwik\Plugins\UsersManager\API;
use Piwik\Plugins\UsersManager\Tasks;
use Piwik\Plugins\UsersManager\UserUpdater;
use Piwik\Scheduler\Scheduler;
use Piwik\Scheduler\Task;
use Piwik\Settings\Storage\UserScopedSettingsAccessManager;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * @group UsersManager
 * @group TasksTest
 */
class TasksTest extends IntegrationTestCase
{
    public function testSetUserDefaultReportPreferenceStoresASiteEachUserCanView(): void
    {
        Fixture::createWebsite('2014-01-01 00:00:00');
        Fixture::createWebsite('2014-01-01 00:00:00');

        $settingsStore = StaticContainer::get(UserScopedSettingsAccessManager::class);

        Access::doAsSuperUser(function () use ($settingsStore): void {
            $api = API::getInstance();

            $api->addUser('viewer', 'password1234', 'viewer@example.com');
            $api->setUserAccess('viewer', 'view', [2]);

            $api->addUser('noAccess', 'password1234', 'noaccess@example.com');

            $api->addUser('otherSuperUser', 'password1234', 'super@example.com');
            (new UserUpdater())->setSuperUserAccessWithoutCurrentPassword('otherSuperUser', true);

            // a value of the wrong type, as it could be stored before preferences were typed
            $api->addUser('wrongType', 'password1234', 'wrongtype@example.com');
            $api->setUserAccess('wrongType', 'view', [1]);
            $settingsStore->set('UsersManager', 'wrongType', API::PREFERENCE_DEFAULT_REPORT, ['1']);
        });

        $taskName = Task::getTaskName(Tasks::class, 'setUserDefaultReportPreference');
        $result = StaticContainer::get(Scheduler::class)->runTaskNow($taskName);

        self::assertStringNotContainsString('ERROR', $result);
        self::assertSame('2', $this->getStoredDefaultReport('viewer'));
        self::assertSame('1', $this->getStoredDefaultReport('otherSuperUser'));
        self::assertSame('1', $this->getStoredDefaultReport('wrongType'));
        self::assertFalse($settingsStore->get('UsersManager', 'noAccess', API::PREFERENCE_DEFAULT_REPORT, false));
    }

    private function getStoredDefaultReport(string $login): string
    {
        $value = StaticContainer::get(UserScopedSettingsAccessManager::class)
            ->get('UsersManager', $login, API::PREFERENCE_DEFAULT_REPORT, false);

        self::assertIsScalar($value);

        return (string) $value;
    }
}
