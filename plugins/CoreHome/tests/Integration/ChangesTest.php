<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CoreHome\tests\Integration;

use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Tests\Fixtures\CreateChanges;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Piwik\Changes\Model as ChangesModel;
use Piwik\Changes\UserChanges;

/**
 * @group CoreHome
 * @group CoreHomeTest
 * @group CoreHomeChanges
 */
class ChangesTest extends IntegrationTestCase
{
    /**
     * @var CreateChanges
     */
    public static $fixture;

    public function testCoreHomeChangesShouldNotReturnChangesOlderThan6Months()
    {
        $changesModel = new ChangesModel();
        $changes = $changesModel->getChangeItems();
        self::assertCount(3, $changes);
        self::assertNotContains(1, array_column($changes, 'idchange'));
    }

    public function testCoreHomeChangesShouldSortChangeListMostRecentFirst()
    {
        $json = '{"idchange":4,"plugin_name":"CoreHome","version":"4.6.0b5","title":"New feature x added","description":"Now you can do a with b like this","link_name":"For more information go here","link":"https:\/\/www.matomo.org"}';
        $changesModel = new ChangesModel();
        $changes = $changesModel->getChangeItems();
        $r = reset($changes);
        unset($r['created_time']);
        $this->assertEquals($json, json_encode($r, true));
    }

    public function testCoreHomeChangesShouldAllowChangeItemAddWithoutLink()
    {
        $json = '{"idchange":3,"plugin_name":"CustomAlerts","version":"4.5.0","title":"New feature y added","description":"Now you can do c with d like this","link_name":null,"link":null}';
        $changesModel = new ChangesModel();
        $changes = $changesModel->getChangeItems();
        $r = $changes[1];
        unset($r['created_time']);
        $this->assertEquals($json, json_encode($r, true));
    }

    public function testUserChangesShouldReturnAllChangesIfUserHasNeverMarkedChangesAsRead()
    {
        $userChanges = $this->getUserChangesWithLastViewed(null);
        self::assertSame([4, 3, 2], array_column($userChanges->getChanges(), 'idchange'));
    }

    public function testUserChangesShouldOnlyReturnUnreadChangesIfUserHasMarkedOlderChangesAsRead()
    {
        $userChanges = $this->getUserChangesWithLastViewed(3);
        self::assertSame([4], array_column($userChanges->getChanges(), 'idchange'));
    }

    public function testUserChangesShouldReturnAllChangesIfUserHasAlreadyReadAllChanges()
    {
        $userChanges = $this->getUserChangesWithLastViewed(4);
        self::assertSame([4, 3, 2], array_column($userChanges->getChanges(), 'idchange'));
    }

    public function testUserChangesShouldUpdateChangesShownTimeWhenGettingChanges()
    {
        $userChanges = $this->getUserChangesWithLastViewed(3);
        $usersModel = new UsersModel();
        $usersModel->updateUserFields(Fixture::ADMIN_USER_LOGIN, ['ts_changes_shown' => null]);

        $userChanges->getChanges();

        $user = $usersModel->getUser(Fixture::ADMIN_USER_LOGIN);
        self::assertNotEmpty($user['ts_changes_shown']);
    }

    public function provideContainerConfig()
    {
        return [
            'test.vars.loadChanges' => true,
        ];
    }

    private function getUserChangesWithLastViewed(?int $idchangeLastViewed): UserChanges
    {
        $usersModel = new UsersModel();
        $usersModel->updateUserFields(Fixture::ADMIN_USER_LOGIN, ['idchange_last_viewed' => $idchangeLastViewed]);

        return new UserChanges($usersModel->getUser(Fixture::ADMIN_USER_LOGIN));
    }
}

ChangesTest::$fixture = new CreateChanges();
