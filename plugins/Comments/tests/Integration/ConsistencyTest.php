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
use Piwik\EventDispatcher;
use Piwik\Plugins\Comments\CommentService;
use Piwik\Plugins\Comments\Dao\ReactionDao;
use Piwik\Plugins\Comments\Dao\WatchDao;
use Piwik\Plugins\Comments\Embeds\ReportCatalog;
use Piwik\Plugins\Comments\ReferenceType;
use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;
use Piwik\Plugins\Comments\tests\Framework\TestReferenceType;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Tests\Framework\Mock\FakeAccess;

/**
 * Saving consistently (B5, M4), payload limits (M3), deep-link lookup (B9), caches per user (P1) and the contract of
 * reference types (B2).
 *
 * @group Comments
 * @group CommentsIntegration
 */
class ConsistencyTest extends CommentsTestCase
{
    // B5

    public function testAFailingWatchWriteSavesNothing(): void
    {
        $failingWatches = new class extends WatchDao {
            public function watchAutomatically(int $idSite, string $referenceType, string $referenceId, array $registrations): void
            {
                throw new \RuntimeException('The watch table is not writable');
            }
        };
        $service = StaticContainer::getContainer()->make(CommentService::class, ['watchDao' => $failingWatches]);

        try {
            $service->add(1, new TestReferenceType(), 'obj-1', 'not saved @view1', 0, '', 'write1', false);
            $this->fail('The comment was saved without its watches');
        } catch (\RuntimeException $e) {
            $this->assertSame('The watch table is not writable', $e->getMessage());
        }

        $this->assertSame('0', (string) Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('comment')));
        $this->assertSame([], $this->sentMails());
    }

    public function testAFailingListenerStillReturnsSuccessWithExactlyOneSavedComment(): void
    {
        $this->observe('Comments.commentAdded', static function () {
            throw new \RuntimeException('A listener failed');
        });

        $this->as('write1');
        $result = $this->api->addComment(1, self::REF, 'obj-1', 'saved once @view1');

        $this->assertTrue($result['success']);
        $this->assertSame(1, (int) Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('comment')));
        $this->assertSame($result['comment']['id'], $this->thread()['comments'][0]['id']);
        // the emails are sent after the failed listener
        $this->assertSame(['view1@example.invalid'], array_column($this->sentMails(), 'to'));
    }

    public function testAFailingUpdateListenerStillReturnsSuccess(): void
    {
        $this->as('write1');
        $comment = $this->addComment('first');
        $this->observe('Comments.commentUpdated', static function () {
            throw new \RuntimeException('A listener failed');
        });

        $result = $this->api->updateComment(1, $comment['id'], 'second');

        $this->assertTrue($result['success']);
        $this->assertSame('second', $this->thread()['comments'][0]['text']);
    }

    // M4

    public function testAnEditFromAStaleTabOnlyNotifiesMentionsTheSavedTextDoesNotHave(): void
    {
        $this->as('write1');
        $comment = $this->addComment('ping @view1');
        $this->mails = [];
        // tab A adds @admin1
        $this->api->updateComment(1, $comment['id'], 'ping @view1 and @admin1');
        $this->assertSame(['admin1@example.invalid'], array_column($this->sentMails(), 'to'));
        $this->mails = [];

        // tab B still shows the first text and adds @admin1 and @superuser: last write wins, admin1 isn't told twice
        $this->api->updateComment(1, $comment['id'], 'ping @view1, @admin1 and @superuser');

        $this->assertSame(['superuser@example.invalid'], array_column($this->sentMails(), 'to'));
        $this->assertSame('ping @view1, @admin1 and @superuser', $this->thread()['comments'][0]['text']);
    }

    public function testAnEditOfACommentDeletedMeanwhileChangesNothing(): void
    {
        $this->as('write1');
        $comment = $this->addComment('to be deleted');
        $this->mails = [];
        $stored = Db::fetchRow('SELECT * FROM ' . Common::prefixTable('comment') . ' WHERE idcomment = ?', [$comment['id']]);
        $this->api->deleteComment(1, $comment['id']);

        try {
            StaticContainer::get(CommentService::class)->update(1, new TestReferenceType(), $stored, 'too late @view1', 'write1', false);
            $this->fail('A deleted comment was edited');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('deleted', $e->getMessage());
        }
        $this->assertSame([], $this->sentMails());
    }

    // M3

    public function testReactionsListAtMostTenNamesPerEmojiAndCountTheOthers(): void
    {
        $comment = $this->addComment('popular');
        $model = new UsersModel();
        $registered = Date::now()->subDay(1)->getDatetime();
        for ($i = 1; $i <= 12; $i++) {
            $login = sprintf('fan%02d', $i);
            $model->addUser($login, password_hash('x', PASSWORD_DEFAULT), $login . '@example.invalid', $registered);
            $model->addUserAccess($login, 'view', [1]);
            Db::query(
                'INSERT INTO ' . Common::prefixTable('comment_reaction') . ' (idcomment, login, emoji, created_at) VALUES (?, ?, ?, ?)',
                [$comment['id'], $login, 'heart', Date::now()->addPeriod($i, 'second')->getDatetime()]
            );
        }
        // a reaction of a deleted user isn't counted
        Db::query(
            'INSERT INTO ' . Common::prefixTable('comment_reaction') . ' (idcomment, login, emoji, created_at) VALUES (?, ?, ?, ?)',
            [$comment['id'], 'gone', 'heart', Date::now()->getDatetime()]
        );

        $this->as('fan12');
        $heart = $this->thread()['comments'][0]['reactions'][0];

        $this->assertSame(ReactionDao::ROSTER_SIZE, count($heart['users']));
        $this->assertSame(12, $heart['count']);
        $this->assertSame(2, $heart['others']);
        $this->assertSame(['fan01', 'fan02', 'fan03', 'fan04', 'fan05', 'fan06', 'fan07', 'fan08', 'fan09', 'fan10'], $heart['users']);
        // reacted, although not among the names listed
        $this->assertTrue($heart['reacted']);
    }

    // B9

    public function testTheLocationOfACommentFarDownTheConversationIsItsPage(): void
    {
        // 120 comments inserted at once: not a flood for the global rate limit
        \Piwik\Config::getInstance()->Comments = ['rate_limit_global_burst_comments' => 0];
        $table = Common::prefixTable('comment');
        $now = Date::now()->getDatetime();
        for ($i = 1; $i <= 120; $i++) {
            Db::query(
                'INSERT INTO ' . $table . ' (idsite, reference_type, reference_id, parent_id, login, content, created_at) VALUES (1, ?, ?, NULL, ?, ?, ?)',
                [self::REF, 'obj-1', 'admin1', 'comment ' . $i, $now]
            );
        }
        $ids = array_map('intval', array_column(Db::fetchAll('SELECT idcomment FROM ' . $table . ' ORDER BY idcomment'), 'idcomment'));
        $this->as('write1');
        $reply = $this->addComment('a reply far down', 'obj-1', $ids[109]);

        $this->as('view1');
        $location = $this->api->getCommentLocation(1, self::REF, 'obj-1', $reply['id']);
        $this->assertSame(['found' => true, 'idComment' => $reply['id'], 'topLevelId' => $ids[109], 'after' => $ids[99]], $location);
        $page = $this->thread('obj-1', 'oldest', 1, $location['after']);
        $this->assertSame($ids[100], $page['comments'][0]['id']);
        $this->assertContains($reply['id'], array_column($page['comments'][9]['replies'], 'id'));

        $newest = $this->api->getCommentLocation(1, self::REF, 'obj-1', $ids[5], 'newest');
        // 114 newer top-level comments: the third page, after the 100th newest
        $this->assertSame($ids[20], $newest['after']);
        $this->assertContains($ids[5], array_column($this->thread('obj-1', 'newest', 1, $newest['after'])['comments'], 'id'));

        $first = $this->api->getCommentLocation(1, self::REF, 'obj-1', $ids[3]);
        $this->assertSame(0, $first['after']);
    }

    public function testTheLocationIsOnlyFoundInItsOwnConversationAndWithAccess(): void
    {
        $this->as('write1');
        $comment = $this->addComment('here');
        $other = $this->addComment('elsewhere', 'obj-2');

        $this->assertSame(['found' => false], $this->api->getCommentLocation(1, self::REF, 'obj-1', $other['id']));
        $this->assertSame(['found' => false], $this->api->getCommentLocation(1, self::REF, 'obj-1', 999999));

        $this->api->deleteComment(1, $comment['id']);
        $this->assertSame(['found' => false], $this->api->getCommentLocation(1, self::REF, 'obj-1', $comment['id']));

        $this->as('view2');
        $this->expectException(\Exception::class);
        $this->api->getCommentLocation(1, self::REF, 'obj-2', $other['id']);
    }

    // P1

    public function testTheReportCatalogIsNotSharedBetweenUsersInTheSameRequest(): void
    {
        $this->observe('API.getReportMetadata.end', static function (&$reports) {
            if (\Piwik\Piwik::hasUserSuperUserAccess()) {
                foreach ($reports as $report) {
                    if ($report['module'] === 'VisitsSummary' && $report['action'] === 'get') {
                        $reports[] = ['name' => 'Super users only', 'module' => 'SuperOnly'] + $report;
                        break;
                    }
                }
            }
        });
        $catalog = StaticContainer::get(ReportCatalog::class);

        $this->assertNotNull($catalog->findByUniqueId(1, 'day', '2026-05-01', 'SuperOnly_get'));

        // another user in the same request (e.g. a bulk request), without resetting anything
        FakeAccess::clearAccess(false, [], [1], 'view1');
        $this->assertNull($catalog->findByUniqueId(1, 'day', '2026-05-01', 'SuperOnly_get'));
    }

    // B2

    public function testEveryReferenceTypeStatesItsVisibilityAndExistencePolicy(): void
    {
        $class = new \ReflectionClass(ReferenceType::class);
        $this->assertTrue($class->getMethod('isVisibleToUser')->isAbstract());
        $this->assertTrue($class->getMethod('getExistingReferenceIds')->isAbstract());
    }

    public function testEmailsNeverNameAttachedReports(): void
    {
        $this->as('write1');
        $this->addComment('@view1 look', 'obj-1', 0, 1, [
            ['report' => 'VisitsSummary_get', 'metric' => 'nb_visits', 'period' => 'day', 'date' => '2026-05-06', 'segment' => ''],
            ['report' => 'VisitsSummary_get', 'metric' => 'nb_actions', 'period' => 'day', 'date' => '2026-05-06', 'segment' => ''],
        ]);

        $mail = $this->sentMails()[0];
        $this->assertStringContainsString('[2 attached reports]', $mail['text']);
        $this->assertStringNotContainsString('Visits Summary', $mail['text']);
        $this->assertStringNotContainsString('Visits Summary', $mail['html']);
    }

    public function testAnObjectTheRecipientMayNotSeeSendsThemNothing(): void
    {
        $this->as('superuser');
        $this->addComment('@view1 secret', 'private-1');

        $this->assertSame([], $this->sentMails());
    }

    private function observe(string $event, callable $callback): void
    {
        // (the event dispatcher is created again for every test)
        EventDispatcher::getInstance()->addObserver($event, $callback);
    }
}
