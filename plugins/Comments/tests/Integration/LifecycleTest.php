<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Integration;

use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Db;
use Piwik\Piwik;
use Piwik\Plugins\Comments\Comments;
use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Updater\Migration\Factory as MigrationFactory;
use Piwik\Updater\Migration\Plugin\Activate;

/**
 * What happens to conversations when websites and users are deleted, and installing and uninstalling the plugin.
 *
 * @group Comments
 * @group CommentsIntegration
 */
class LifecycleTest extends CommentsTestCase
{
    public function testDeletingASiteDeletesItsCommentsReactionsAndWatches(): void
    {
        $one = $this->addComment('on site 1');
        $this->api->toggleReaction(1, $one['id'], 'heart');
        $two = $this->addComment('on site 2', 'site2-a', 0, 2);
        $this->api->toggleReaction(2, $two['id'], 'heart');

        Piwik::postEvent('SitesManager.deleteSite.end', [1]);

        $this->assertSame(['2'], $this->column('comment', 'idsite'));
        $this->assertSame([(string) $two['id']], $this->column('comment_reaction', 'idcomment'));
        $this->assertSame(['2'], $this->column('comment_watch', 'idsite'));
    }

    public function testDeletingAUserKeepsTheirCommentsAsDeletedUserAndDropsReactionsAndWatches(): void
    {
        $this->as('deleted');
        $comment = $this->addComment('I will be gone');
        $this->api->toggleReaction(1, $comment['id'], 'eyes');

        (new UsersModel())->deleteUser('deleted');
        Piwik::postEvent('UsersManager.deleteUser', ['deleted']);

        $this->assertSame([''], $this->column('comment', 'login'));
        $this->assertSame([], $this->column('comment_reaction', 'login'));
        $this->assertSame([], $this->column('comment_watch', 'login'));

        $this->as('view1');
        $shown = $this->thread()['comments'][0];
        $this->assertSame(Piwik::translate('Comments_DeletedUser'), $shown['author']['name']);
        $this->assertTrue($shown['author']['isDeleted']);
        $this->assertSame('', $shown['author']['login']);
        $this->assertSame('I will be gone', $shown['contentParts'][0]['text']);
    }

    public function testAUserCreatedLaterWithTheSameLoginDoesNotOwnTheOldComments(): void
    {
        $this->as('deleted');
        $comment = $this->addComment('old');
        (new UsersModel())->deleteUser('deleted');
        Piwik::postEvent('UsersManager.deleteUser', ['deleted']);

        $model = new UsersModel();
        $model->addUser('deleted', password_hash('x', PASSWORD_DEFAULT), 'new@example.invalid', '2026-12-01 00:00:00');
        $model->addUserAccess('deleted', 'view', [1]);
        $this->as('deleted');

        $shown = $this->thread()['comments'][0];
        $this->assertFalse($shown['canEdit']);
        $this->assertFalse($shown['canDelete']);
        $this->expectExceptionMessage(Piwik::translate('Comments_ErrorEditOwnOnly'));
        $this->api->updateComment(1, $comment['id'], 'taking over');
    }

    public function testDeletionsWhileThePluginWasDeactivatedAreAppliedOnActivation(): void
    {
        $this->as('deleted');
        $comment = $this->addComment('mine');
        $this->api->toggleReaction(1, $comment['id'], 'eyes');
        $this->as('superuser');
        $this->addComment('on site 2', 'site2-a', 0, 2);
        // deactivated: the plugin gets no events
        (new UsersModel())->deleteUser('deleted');
        Db::query('DELETE FROM ' . Common::prefixTable('site') . ' WHERE idsite = 2');

        (new Comments())->activate();

        $this->assertSame(['1'], $this->column('comment', 'idsite'));
        $this->assertSame([''], $this->column('comment', 'login'));
        $this->assertSame([], $this->column('comment_reaction', 'login'));
        $this->assertNotContains('deleted', $this->column('comment_watch', 'login'));
        $this->assertNotContains('2', $this->column('comment_watch', 'idsite'));
    }

    public function testALoginDeletedAndCreatedAgainWhileThePluginWasDeactivatedDoesNotInheritComments(): void
    {
        $this->as('deleted');
        $comment = $this->addComment('written by the first account');
        $this->api->toggleReaction(1, $comment['id'], 'eyes');
        Db::query('UPDATE ' . Common::prefixTable('comment') . " SET created_at = '2026-01-02 00:00:00'");
        Db::query('UPDATE ' . Common::prefixTable('comment_reaction') . " SET created_at = '2026-01-02 00:00:00'");
        Db::query('UPDATE ' . Common::prefixTable('comment_watch') . " SET created_at = '2026-01-02 00:00:00'");
        // deactivated: deleted and created again, the plugin gets no events
        $model = new UsersModel();
        $model->deleteUser('deleted');
        $model->addUser('deleted', password_hash('x', PASSWORD_DEFAULT), 'second@example.invalid', '2026-06-01 00:00:00');
        $model->addUserAccess('deleted', 'view', [1]);

        (new Comments())->activate();

        $this->assertSame([''], $this->column('comment', 'login'));
        $this->assertSame([], $this->column('comment_reaction', 'login'));
        $this->assertNotContains('deleted', $this->column('comment_watch', 'login'));
    }

    public function testUninstallDropsTheTablesAndInstallCreatesThem(): void
    {
        $plugin = new Comments();
        $plugin->uninstall();
        $tables = $this->tables();
        foreach (['comment', 'comment_reaction', 'comment_watch'] as $table) {
            $this->assertNotContains(Common::prefixTable($table), $tables);
        }

        $plugin->install();
        $tables = $this->tables();
        foreach (['comment', 'comment_reaction', 'comment_watch'] as $table) {
            $this->assertContains(Common::prefixTable($table), $tables);
        }
    }

    public function testTheCoreUpdateActivatesThePlugin(): void
    {
        require_once PIWIK_INCLUDE_PATH . '/core/Updates/6.1.0-b3.php';
        $update = new \Piwik\Updates\Updates_6_1_0_b3(StaticContainer::get(MigrationFactory::class));
        $migrations = $update->getMigrations(StaticContainer::get(\Piwik\Updater::class));

        $this->assertCount(1, $migrations);
        $this->assertInstanceOf(Activate::class, $migrations[0]);
        $this->assertStringContainsString('Comments', $migrations[0]->__toString());
    }

    /**
     * @return string[]
     */
    private function tables(): array
    {
        return array_map(static fn ($row) => (string) reset($row), Db::fetchAll("SHOW TABLES LIKE '" . Common::prefixTable('comment') . "%'"));
    }

    /**
     * @return string[]
     */
    private function column(string $table, string $column): array
    {
        return array_map('strval', array_column(Db::fetchAll('SELECT ' . $column . ' FROM ' . Common::prefixTable($table)), $column));
    }
}
