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
use Piwik\Date;
use Piwik\Db;
use Piwik\Piwik;
use Piwik\Plugins\Comments\CommentService;
use Piwik\Plugins\Comments\Dao\CommentDao;
use Piwik\Plugins\Comments\ReferenceTypes;
use Piwik\Plugins\Comments\Tasks;
use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;
use Piwik\Plugins\Comments\tests\Framework\TestReferenceType;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Scheduler\Schedule\Daily;

/**
 * Deletion hardening: indexes for user deletion (2.1), the daily clean-up (2.2), the read-time rule for logins of
 * deleted accounts (2.3, B4), deleting the conversations of deleted objects (3.1, 3.2) and the login collation (P2).
 *
 * @group Comments
 * @group CommentsIntegration
 */
class DeletionTest extends CommentsTestCase
{
    public function tearDown(): void
    {
        TestReferenceType::$deleted = [];
        parent::tearDown();
    }

    // 2.1

    public function testEveryTableHasAnIndexStartingWithTheLogin(): void
    {
        foreach (['comment', 'comment_reaction', 'comment_watch'] as $table) {
            $firstColumns = [];
            foreach (Db::fetchAll('SHOW INDEX FROM ' . Common::prefixTable($table)) as $index) {
                if ((int) $index['Seq_in_index'] === 1) {
                    $firstColumns[] = $index['Column_name'];
                }
            }
            $this->assertContains('login', $firstColumns, "$table has no index starting with login");
        }
    }

    // 2.2

    public function testTheCleanUpRunsDaily(): void
    {
        $tasks = StaticContainer::get(Tasks::class);
        $tasks->schedule();

        $scheduled = [];
        foreach ($tasks->getScheduledTasks() as $task) {
            if (in_array($task->getMethodName(), ['cleanUpDeletedSitesAndUsers', 'deleteConversationsOfDeletedObjects'], true)) {
                $this->assertInstanceOf(Daily::class, $task->getScheduledTime());
                $scheduled[] = $task->getMethodName();
            }
        }
        $this->assertSame(['cleanUpDeletedSitesAndUsers', 'deleteConversationsOfDeletedObjects'], $scheduled);
    }

    public function testTheCleanUpAppliesMissedDeletionsInBatchesAndIsIdempotent(): void
    {
        $this->as('write1');
        $kept = $this->addComment('kept');
        $this->api->toggleReaction(1, $kept['id'], 'heart');

        // more than one batch of everything: of a deleted website, of a deleted user (missed events)
        $count = CommentDao::BATCH_SIZE + 20;
        $this->insertComments($count, 3, 'write1');
        $this->insertComments($count, 1, 'nobody');
        $idComment = (int) Db::fetchOne('SELECT MIN(idcomment) FROM ' . Common::prefixTable('comment') . " WHERE login = 'nobody'");
        $this->insertReactions($idComment, $count, 'nobody');
        $this->insertWatches(3, $count, 'write1');
        $this->insertWatches(1, $count, 'nobody');

        $tasks = StaticContainer::get(Tasks::class);
        $tasks->cleanUpDeletedSitesAndUsers();

        $this->assertSame(0, $this->rows('comment', 'idsite = 3'));
        $this->assertSame($count, $this->rows('comment', "login = ''"));
        $this->assertSame(0, $this->rows('comment', "login = 'nobody'"));
        $this->assertSame(0, $this->rows('comment_reaction', "login = 'nobody'"));
        $this->assertSame(0, $this->rows('comment_watch', "login = 'nobody' OR idsite = 3"));
        // what belongs to existing websites and users stays
        $this->assertSame(1, $this->rows('comment_reaction', "login = 'write1'"));
        $this->assertSame('kept', $this->thread()['comments'][0]['text']);

        $before = $this->snapshot();
        $tasks->cleanUpDeletedSitesAndUsers();
        $this->assertSame($before, $this->snapshot());
    }

    // 2.3 and B4

    public function testALoginCreatedAgainWhileThePluginWasInactiveIsNotTheAuthorReactorWatcherOrMentioned(): void
    {
        $this->as('deleted');
        $comment = $this->addComment('by the first account');
        $this->api->toggleReaction(1, $comment['id'], 'heart');
        $this->as('write1');
        $mention = $this->addComment('ping @deleted');
        $this->as('deleted');
        $this->api->setWatching(1, self::REF, 'obj-1', 1);
        // deleted and created again later, without the plugin knowing
        $this->recreateUser('deleted', Date::now()->addPeriod(2, 'second')->getDatetime());
        $this->mails = [];

        $this->as('deleted');
        $thread = $this->thread();
        $shown = $thread['comments'][0];
        $this->assertTrue($shown['author']['isDeleted']);
        $this->assertSame(Piwik::translate('Comments_DeletedUser'), $shown['author']['name']);
        $this->assertFalse($shown['isOwn']);
        $this->assertFalse($shown['canEdit']);
        $this->assertFalse($shown['canDelete']);
        $this->assertSame([], $shown['reactions']);
        $this->assertFalse($thread['watching']);
        // the mention is plain text, not a mention of the new account
        $this->assertNotContains('mention', array_column($thread['comments'][1]['contentParts'], 'type'));

        foreach (
            [
            fn () => $this->api->updateComment(1, $comment['id'], 'taking over'),
            fn () => $this->api->deleteComment(1, $comment['id']),
            ] as $call
        ) {
            try {
                $call();
                $this->fail('The new account could change the old account\'s comment');
            } catch (\Exception $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        // a new comment doesn't email the new account for the old watch
        $this->as('write1');
        $this->addComment('anyone there?');
        $this->assertSame([], $this->sentMails());
    }

    public function testAnAccountCreatedAgainInTheSameSecondCountsAsTheSameAccount(): void
    {
        // the remaining risk of B4 (no stable user id): documented in REPORT.md
        $this->as('deleted');
        $comment = $this->addComment('same second');
        $this->recreateUser('deleted', (string) Db::fetchOne('SELECT created_at FROM ' . Common::prefixTable('comment') . ' WHERE idcomment = ?', [$comment['id']]));

        $this->as('deleted');
        $this->assertTrue($this->thread()['comments'][0]['canEdit']);
    }

    // 3.1

    public function testTheDeleteReferencesEventDeletesTheConversationsWithoutEmails(): void
    {
        $this->as('write1');
        foreach (['obj-1', 'obj-2', 'obj-3'] as $referenceId) {
            $comment = $this->addComment('about ' . $referenceId . ' @view1', $referenceId);
            $this->api->toggleReaction(1, $comment['id'], 'heart');
            $this->addComment('reply @admin1', $referenceId, $comment['id']);
        }
        $this->as('superuser');
        $this->addComment('same id, other website', 'site2-obj-1', 0, 2);
        $this->mails = [];

        Piwik::postEvent('Comments.deleteReferences', [1, self::REF, ['obj-1', 'obj-2']]);

        $this->assertSame(['obj-3', 'site2-obj-1'], $this->column('comment', 'DISTINCT reference_id'));
        $this->assertSame(['obj-3'], $this->column('comment_watch', 'DISTINCT reference_id', 'idsite = 1'));
        $this->assertSame(1, $this->rows('comment_reaction', '1 = 1'));
        $this->assertSame([], $this->sentMails());
    }

    public function testDeletingManyReferencesWorksInBatches(): void
    {
        $count = CommentDao::BATCH_SIZE * 2 + 10;
        $this->insertComments($count, 1, 'write1', 'bulk-');
        $ids = array_map(static fn ($i) => 'bulk-' . $i, range(1, $count));

        $deleted = StaticContainer::get(CommentService::class)->deleteReferences(1, self::REF, $ids);

        $this->assertSame($count, $deleted);
        $this->assertSame(0, $this->rows('comment', '1 = 1'));
    }

    // 3.2

    public function testTheDailyTaskDeletesConversationsOfObjectsThatNoLongerExist(): void
    {
        $this->as('write1');
        $this->addComment('stays', 'obj-1');
        $gone = $this->addComment('goes', 'obj-2');
        $this->api->toggleReaction(1, $gone['id'], 'heart');
        TestReferenceType::$deleted = ['obj-2'];
        // a type whose plugin is deactivated (not registered) is never swept
        Db::query(
            'INSERT INTO ' . Common::prefixTable('comment') . " (idsite, reference_type, reference_id, login, content, created_at) VALUES (1, 'deactivated', 'x', 'write1', 'kept', ?)",
            [Date::now()->getDatetime()]
        );
        $this->mails = [];

        StaticContainer::get(Tasks::class)->deleteConversationsOfDeletedObjects();

        $this->assertSame(['deactivated|x', 'testobject|obj-1'], $this->column('comment', "CONCAT(reference_type, '|', reference_id)"));
        $this->assertSame(0, $this->rows('comment_reaction', '1 = 1'));
        $this->assertSame(0, $this->rows('comment_watch', "reference_id = 'obj-2'"));
        $this->assertSame([], $this->sentMails());
    }

    public function testTheSweepAsksInBatchesAcrossManyObjects(): void
    {
        $count = CommentDao::BATCH_SIZE + 30;
        $this->insertComments($count, 1, 'write1', 'many-');
        TestReferenceType::$deleted = array_map(static fn ($i) => 'many-' . $i, range(1, $count, 2));

        $types = array_values(StaticContainer::get(ReferenceTypes::class)->all());
        StaticContainer::get(CommentService::class)->deleteReferencesOfDeletedObjects($types);

        $this->assertSame(intdiv($count, 2), $this->rows('comment', '1 = 1'));
        $this->assertSame(0, $this->rows('comment', "reference_id = 'many-1'"));
        $this->assertSame(1, $this->rows('comment', "reference_id = 'many-2'"));
    }

    // P2

    public function testTheLoginColumnsUseTheCollationOfTheUsersTableAlsoWhenItIsALegacyOne(): void
    {
        // an installation whose tables were created with another collation than new tables get: all its login columns
        $userTable = Common::prefixTable('user');
        $commentTables = array_map(static fn ($table) => Common::prefixTable($table), ['comment', 'comment_reaction', 'comment_watch']);
        $columns = array_values(array_filter(Db::fetchAll(
            "SELECT TABLE_NAME, COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME, IS_NULLABLE FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'login' AND TABLE_NAME LIKE ?",
            [Common::prefixTable('') . '%']
        ), static fn ($column) => !in_array($column['TABLE_NAME'], $commentTables, true) && $column['CHARACTER_SET_NAME'] === 'utf8mb4'));
        $original = array_values(array_filter($columns, static fn ($column) => $column['TABLE_NAME'] === $userTable))[0];
        $legacy = $original['COLLATION_NAME'] === 'utf8mb4_general_ci' ? 'utf8mb4_unicode_ci' : 'utf8mb4_general_ci';
        $alter = static function (array $column, string $collation): void {
            Db::exec(sprintf(
                'ALTER TABLE `%s` MODIFY `login` %s CHARACTER SET utf8mb4 COLLATE %s %s',
                $column['TABLE_NAME'],
                $column['COLUMN_TYPE'],
                $collation,
                $column['IS_NULLABLE'] === 'YES' ? 'NULL' : 'NOT NULL'
            ));
        };

        foreach ($columns as $column) {
            $alter($column, $legacy);
        }
        try {
            $plugin = new \Piwik\Plugins\Comments\Comments();
            $plugin->uninstall();
            $plugin->install();

            foreach (['comment', 'comment_reaction', 'comment_watch'] as $table) {
                $this->assertSame($legacy, Db::fetchOne(
                    'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                    [Common::prefixTable($table), 'login']
                ), $table);
            }

            // the joins with the users table work
            $this->as('write1');
            $comment = $this->addComment('collations @view1');
            $this->api->toggleReaction(1, $comment['id'], 'heart');
            $this->assertSame(['write1'], $this->thread()['comments'][0]['reactions'][0]['users']);
            StaticContainer::get(Tasks::class)->cleanUpDeletedSitesAndUsers();
            $this->assertSame(1, $this->rows('comment', "login = 'write1'"));
        } finally {
            foreach ($columns as $column) {
                $alter($column, $column['COLLATION_NAME']);
            }
            $plugin = new \Piwik\Plugins\Comments\Comments();
            $plugin->uninstall();
            $plugin->install();
        }
    }

    private function recreateUser(string $login, string $registered): void
    {
        // the plugin doesn't know (deactivated, or the event failed): only the user row goes
        Db::query('DELETE FROM ' . Common::prefixTable('user') . ' WHERE login = ?', [$login]);
        Db::query('DELETE FROM ' . Common::prefixTable('access') . ' WHERE login = ?', [$login]);
        $model = new UsersModel();
        $model->addUser($login, password_hash('x', PASSWORD_DEFAULT), 'second-' . $login . '@example.invalid', $registered);
        $model->addUserAccess($login, 'view', [1]);
    }

    private function insertComments(int $count, int $idSite, string $login, string $referencePrefix = ''): void
    {
        $values = [];
        $now = Date::now()->getDatetime();
        for ($i = 1; $i <= $count; $i++) {
            $referenceId = $referencePrefix === '' ? 'obj-1' : $referencePrefix . $i;
            $values[] = sprintf("(%d, '%s', '%s', '%s', 'bulk', '%s')", $idSite, self::REF, $referenceId, $login, $now);
        }
        Db::query('INSERT INTO ' . Common::prefixTable('comment') . ' (idsite, reference_type, reference_id, login, content, created_at) VALUES ' . implode(',', $values));
    }

    private function insertReactions(int $idComment, int $count, string $login): void
    {
        $values = [];
        for ($i = 0; $i < $count; $i++) {
            $values[] = sprintf("(%d, '%s', 'heart', '%s')", $idComment + $i, $login, Date::now()->getDatetime());
        }
        Db::query('INSERT INTO ' . Common::prefixTable('comment_reaction') . ' (idcomment, login, emoji, created_at) VALUES ' . implode(',', $values));
    }

    private function insertWatches(int $idSite, int $count, string $login): void
    {
        $values = [];
        for ($i = 1; $i <= $count; $i++) {
            $values[] = sprintf("(%d, '%s', 'w-%d', '%s', 1, '%s')", $idSite, self::REF, $i, $login, Date::now()->getDatetime());
        }
        Db::query('INSERT INTO ' . Common::prefixTable('comment_watch') . ' (idsite, reference_type, reference_id, login, watching, created_at) VALUES ' . implode(',', $values));
    }

    private function rows(string $table, string $where): int
    {
        return (int) Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable($table) . ' WHERE ' . $where);
    }

    /**
     * @return string[]
     */
    private function column(string $table, string $expression, string $where = '1 = 1'): array
    {
        $values = array_map('strval', array_column(Db::fetchAll('SELECT ' . $expression . ' AS value FROM ' . Common::prefixTable($table) . ' WHERE ' . $where), 'value'));
        sort($values);

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            Db::fetchAll('SELECT * FROM ' . Common::prefixTable('comment') . ' ORDER BY idcomment'),
            Db::fetchAll('SELECT * FROM ' . Common::prefixTable('comment_reaction') . ' ORDER BY idcomment, login, emoji'),
            Db::fetchAll('SELECT * FROM ' . Common::prefixTable('comment_watch') . ' ORDER BY idsite, reference_id, login'),
        ];
    }
}
