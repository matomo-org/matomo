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
use Piwik\Db;
use Piwik\Piwik;
use Piwik\Plugins\Comments\CommentService;
use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;

/**
 * The Comments API against the database: threads, replies, edits, deletes, reactions, watching, mentions, limits and
 * site isolation.
 *
 * @group Comments
 * @group CommentsIntegration
 */
class ApiTest extends CommentsTestCase
{
    public function testAThreadListsCommentsWithTheirRepliesOldestFirst(): void
    {
        $first = $this->addComment('first');
        $second = $this->addComment('second');
        $reply = $this->addComment('reply to first', 'obj-1', $first['id']);

        $thread = $this->thread();

        $this->assertSame(3, $thread['total']);
        $this->assertSame([$first['id'], $second['id']], array_column($thread['comments'], 'id'));
        $this->assertSame([$reply['id']], array_column($thread['comments'][0]['replies'], 'id'));
        $this->assertSame($first['id'], $thread['comments'][0]['replies'][0]['parentId']);
        $this->assertFalse($thread['hasMore']);
        $this->assertNull($thread['nextCursor']);
    }

    public function testNewestFirstKeepsRepliesOldestFirst(): void
    {
        $first = $this->addComment('first');
        $second = $this->addComment('second');
        $replyA = $this->addComment('a', 'obj-1', $first['id']);
        $replyB = $this->addComment('b', 'obj-1', $first['id']);

        $thread = $this->thread('obj-1', 'newest');

        $this->assertSame([$second['id'], $first['id']], array_column($thread['comments'], 'id'));
        $this->assertSame([$replyA['id'], $replyB['id']], array_column($thread['comments'][1]['replies'], 'id'));
    }

    public function testAnInvalidSortIsRejected(): void
    {
        $this->expectExceptionMessage(Piwik::translate('Comments_ErrorInvalidSort'));
        $this->thread('obj-1', 'random');
    }

    public function testAReplyToAReplyGoesUnderTheSameTopLevelComment(): void
    {
        $top = $this->addComment('top');
        $reply = $this->addComment('reply', 'obj-1', $top['id']);
        $replyToReply = $this->addComment('reply to reply', 'obj-1', $reply['id']);

        $this->assertSame($top['id'], $replyToReply['parentId']);
        $this->assertCount(2, $this->thread()['comments'][0]['replies']);
    }

    public function testAReplyMustBelongToTheSameConversation(): void
    {
        $top = $this->addComment('top', 'obj-1');

        $this->expectExceptionMessage(Piwik::translate('Comments_ErrorCommentNotFound'));
        $this->addComment('reply elsewhere', 'obj-2', $top['id']);
    }

    public function testRepliesAreLimited(): void
    {
        $top = $this->addComment('top');
        $table = Common::prefixTable('comment');
        for ($i = 0; $i < CommentService::MAX_REPLIES; $i++) {
            Db::query("INSERT INTO $table (idsite, reference_type, reference_id, parent_id, login, content, created_at) VALUES (1, ?, 'obj-1', ?, 'view1', 'x', NOW())", [self::REF, $top['id']]);
        }

        $this->expectExceptionMessage(Piwik::translate('Comments_ErrorTooManyReplies', [CommentService::MAX_REPLIES]));
        $this->addComment('one too many', 'obj-1', $top['id']);
    }

    public function testPagesOfFiftyTopLevelComments(): void
    {
        $table = Common::prefixTable('comment');
        for ($i = 1; $i <= 52; $i++) {
            Db::query("INSERT INTO $table (idsite, reference_type, reference_id, login, content, created_at) VALUES (1, ?, 'obj-1', 'view1', ?, NOW())", [self::REF, "comment $i"]);
        }

        $first = $this->thread();
        $this->assertCount(50, $first['comments']);
        $this->assertTrue($first['hasMore']);
        $this->assertSame(52, $first['total']);

        $second = $this->thread('obj-1', 'oldest', 1, (int) $first['nextCursor']);
        $this->assertCount(2, $second['comments']);
        $this->assertFalse($second['hasMore']);
        $this->assertSame('comment 51', $second['comments'][0]['contentParts'][0]['text']);
    }

    public function testThreadQueriesDoNotGrowWithTheNumberOfCommentsRepliesReactionsAndUsers(): void
    {
        $this->addComment('only one');
        $this->as('superuser');
        $small = $this->countQueries(fn () => $this->thread());

        foreach (['view1', 'write1', 'admin1'] as $login) {
            $this->as($login);
            $top = $this->addComment("by $login @view1 @write1");
            $this->addComment('reply', 'obj-1', $top['id']);
            $this->api->toggleReaction(1, $top['id'], 'heart');
            $this->api->toggleReaction(1, $top['id'], 'eyes');
        }
        $this->as('superuser');
        $large = $this->countQueries(fn () => $this->thread());

        $this->assertSame($small, $large);
        $this->assertLessThanOrEqual(10, $large);
    }

    public function testContentIsReturnedAsPartsAndNeverAsHtml(): void
    {
        $comment = $this->addComment("<img src=x onerror=alert(1)> hi @view1 see https://matomo.org\nline 2");

        $this->assertSame([
            ['type' => 'text', 'text' => '<img src=x onerror=alert(1)> hi '],
            ['type' => 'mention', 'text' => '@view1', 'login' => 'view1'],
            ['type' => 'text', 'text' => ' see '],
            ['type' => 'link', 'text' => 'https://matomo.org', 'url' => 'https://matomo.org'],
            ['type' => 'text', 'text' => "\nline 2"],
        ], $comment['contentParts']);
    }

    public function testTokenLikeTextTypedLiterallyStaysText(): void
    {
        $comment = $this->addComment('literal @[view1] here');

        $this->assertSame([['type' => 'text', 'text' => 'literal @[view1] here']], $comment['contentParts']);
        $this->assertSame('literal @[view1] here', $comment['text']);
    }

    public function testMentionsOfUsersWithoutAccessOrUnknownUsersAreText(): void
    {
        $comment = $this->addComment('@view2 @nobody @view1');

        $this->assertSame([
            ['type' => 'text', 'text' => '@view2 @nobody '],
            ['type' => 'mention', 'text' => '@view1', 'login' => 'view1'],
        ], $comment['contentParts']);
    }

    public function testAMentionOfAUserWhoLaterLostAccessIsShownAsText(): void
    {
        $this->addComment('@removed please check');
        (new \Piwik\Plugins\UsersManager\Model())->removeUserAccess('removed', 'view', [1]);
        $this->as('view1');

        $this->assertSame('text', $this->thread()['comments'][0]['contentParts'][0]['type']);
    }

    public function testFiveThousandCharactersAreAcceptedAndOneMoreIsNot(): void
    {
        $emoji = str_repeat('👍', 5000);
        $this->assertSame(5000, mb_strlen($this->addComment($emoji)['text']));

        $this->expectExceptionMessage(Piwik::translate('Comments_ErrorCommentTooLong', [5000]));
        $this->addComment(str_repeat('a', 5001));
    }

    public function testAnEmptyCommentIsRejected(): void
    {
        $this->expectExceptionMessage(Piwik::translate('Comments_ErrorEmptyComment'));
        $this->addComment(" \n\t ");
    }

    public function testUnicodeEmojiAndRtlTextAreStoredUnchanged(): void
    {
        $text = "مرحبا بالعالم 👋🏽 Grüße — 日本語 ‮reversed‬ " . str_repeat('x', 300);
        $comment = $this->addComment($text);

        $this->assertSame($text, $comment['text']);
        $this->assertSame($text, $this->thread()['comments'][0]['contentParts'][0]['text']);
    }

    public function testOnlyTheAuthorCanEditAndTheEditIsMarked(): void
    {
        $this->as('view1');
        $comment = $this->addComment('original');
        $this->assertNull($comment['updatedAt']);

        $updated = $this->api->updateComment(1, $comment['id'], 'changed')['comment'];
        $this->assertSame('changed', $updated['text']);
        $this->assertNotNull($updated['updatedAt']);

        $this->as('write1');
        $this->expectExceptionMessage(Piwik::translate('Comments_ErrorEditOwnOnly'));
        $this->api->updateComment(1, $comment['id'], 'not mine');
    }

    public function testDeletingACommentWithRepliesLeavesAPlaceholder(): void
    {
        $top = $this->addComment('top');
        $this->addComment('reply', 'obj-1', $top['id']);
        $lonely = $this->addComment('no replies');

        $this->api->deleteComment(1, $top['id']);
        $this->api->deleteComment(1, $lonely['id']);
        $thread = $this->thread();

        $this->assertSame(1, $thread['total']);
        $this->assertCount(1, $thread['comments']);
        $placeholder = $thread['comments'][0];
        $this->assertTrue($placeholder['isDeleted']);
        $this->assertSame([], $placeholder['contentParts']);
        $this->assertNull($placeholder['text']);
        $this->assertFalse($placeholder['canReact']);
        $this->assertCount(1, $placeholder['replies']);

        // soft delete: the rows stay
        $this->assertSame(2, (int) Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('comment') . ' WHERE deleted_at IS NOT NULL'));
    }

    public function testADeletedParentDisappearsWithItsLastReply(): void
    {
        $top = $this->addComment('top');
        $reply = $this->addComment('reply', 'obj-1', $top['id']);
        $this->api->deleteComment(1, $top['id']);
        $this->api->deleteComment(1, $reply['id']);

        $this->assertSame([], $this->thread()['comments']);
    }

    public function testReactingToOrEditingADeletedCommentFails(): void
    {
        $this->as('view1');
        $comment = $this->addComment('soon gone');
        $this->as('superuser');
        $this->api->deleteComment(1, $comment['id']);

        $this->as('view1');
        foreach (
            [
            fn () => $this->api->toggleReaction(1, $comment['id'], 'heart'),
            fn () => $this->api->updateComment(1, $comment['id'], 'too late'),
            fn () => $this->addComment('reply', 'obj-1', $comment['id']),
            ] as $call
        ) {
            try {
                $call();
                $this->fail('An action on a deleted comment succeeded');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame(Piwik::translate('Comments_ErrorCommentDeleted'), $e->getMessage());
            }
        }
    }

    public function testReactionsToggleAndListWhoReacted(): void
    {
        $comment = $this->addComment('react to me');
        $this->as('view1');
        $this->api->toggleReaction(1, $comment['id'], 'thumbsup');
        $this->as('write1');
        $reactions = $this->api->toggleReaction(1, $comment['id'], 'thumbsup')['reactions'];

        $this->assertSame([[
            'code' => 'thumbsup', 'emoji' => '👍', 'count' => 2, 'reacted' => true, 'users' => ['view1', 'write1'], 'others' => 0,
        ]], $reactions);

        $after = $this->api->toggleReaction(1, $comment['id'], 'thumbsup')['reactions'];
        $this->assertSame(1, $after[0]['count']);
        $this->assertFalse($after[0]['reacted']);
        $this->assertSame(['view1'], $after[0]['users']);
    }

    public function testAnUnknownReactionIsRejected(): void
    {
        $comment = $this->addComment('x');
        $this->expectExceptionMessage(Piwik::translate('Comments_ErrorInvalidReaction'));
        $this->api->toggleReaction(1, $comment['id'], 'skull');
    }

    public function testPostingWatchesTheConversationUnlessTheUserStoppedWatching(): void
    {
        $this->as('view1');
        $this->assertFalse($this->thread()['watching']);
        $this->addComment('hello');
        $this->assertTrue($this->thread()['watching']);

        $this->api->setWatching(1, self::REF, 'obj-1', 0);
        $this->addComment('again');
        $this->assertFalse($this->thread()['watching']);
    }

    public function testMentionSuggestionsAreUsersWithAccessWithoutEmails(): void
    {
        $this->as('view1');
        $users = $this->api->getMentionableUsers(1, self::REF, 'obj-1', '');
        $logins = array_column($users, 'login');

        // super users have access to every website; the current user can be mentioned too
        $this->assertSame(['admin1', 'deleted', 'removed', 'superuser', 'view1', 'write1'], $logins);
        foreach ($users as $user) {
            $this->assertSame(['login', 'name'], array_keys($user));
        }

        $this->assertSame(['write1'], array_column($this->api->getMentionableUsers(1, self::REF, 'obj-1', 'WRI'), 'login'));
        $this->assertSame(['superuser'], array_column($this->api->getMentionableUsers(1, self::REF, 'obj-1', 'peru'), 'login'));
    }

    public function testSuperUsersCanBeMentionedOnEveryWebsite(): void
    {
        $this->as('view2');
        $comment = $this->addComment('@superuser please have a look', 'site2-a', 0, 2);

        $this->assertSame(['type' => 'mention', 'text' => '@superuser', 'login' => 'superuser'], $comment['contentParts'][0]);
        $this->assertContains('superuser', array_column($this->api->getMentionableUsers(2, self::REF, 'site2-a', 'sup'), 'login'));
    }

    public function testNumericLoginsCanBeSuggestedAndMentioned(): void
    {
        $model = new \Piwik\Plugins\UsersManager\Model();
        $model->addUser('12345', password_hash('x', PASSWORD_DEFAULT), 'numeric@example.invalid', '2026-01-01 00:00:00');
        $model->addUserAccess('12345', 'view', [1]);
        $this->as('view1');

        $this->assertSame([['login' => '12345', 'name' => '12345']], $this->api->getMentionableUsers(1, self::REF, 'obj-1', '123'));
        $this->assertContains('12345', array_column($this->api->getMentionableUsers(1, self::REF, 'obj-1', ''), 'login'));
        $comment = $this->addComment('hi @12345');
        $this->assertSame(['type' => 'mention', 'text' => '@12345', 'login' => '12345'], $comment['contentParts'][1]);
    }

    public function testReferenceIdsAreCaseSensitive(): void
    {
        $this->addComment('upper', 'OBJ-A');
        $this->addComment('lower', 'obj-a');

        $this->assertSame(1, $this->thread('OBJ-A')['total']);
        $this->assertSame('upper', $this->thread('OBJ-A')['comments'][0]['contentParts'][0]['text']);
    }

    public function testAnEditOrReactionThatLosesARaceWithADeleteChangesNothing(): void
    {
        $this->as('view1');
        $comment = $this->addComment('loaded before the delete');
        $stored = \Piwik\Container\StaticContainer::get(\Piwik\Plugins\Comments\Dao\CommentDao::class)->get(1, $comment['id']);
        $type = new \Piwik\Plugins\Comments\tests\Framework\TestReferenceType();
        $service = \Piwik\Container\StaticContainer::get(CommentService::class);
        // deleted by someone else after the API loaded it
        \Piwik\Container\StaticContainer::get(\Piwik\Plugins\Comments\Dao\CommentDao::class)->markDeleted(1, $comment['id']);

        foreach (
            [
            fn () => $service->update(1, $type, $stored, 'too late @write1', 'view1', false),
            fn () => $service->toggleReaction(1, $stored, 'heart', 'view1', false),
            ] as $call
        ) {
            try {
                $call();
                $this->fail('A write after the delete succeeded');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame(Piwik::translate('Comments_ErrorCommentDeleted'), $e->getMessage());
            }
        }
        $this->assertSame(0, (int) Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('comment_reaction')));
        // the late edit wrote nothing: the deleted comment's text stays wiped
        $this->assertSame('', \Piwik\Container\StaticContainer::get(\Piwik\Plugins\Comments\Dao\CommentDao::class)->get(1, $comment['id'])['content']);
        $this->assertSame([], $this->sentMails());
    }

    public function testSeveralPeriodsAreStoredAsTheRangeTheyCover(): void
    {
        $comment = $this->addComment('a week of days', 'obj-1', 0, 1, [
            ['report' => 'VisitsSummary_get', 'metric' => 'nb_visits', 'period' => 'day', 'date' => '2026-04-29,2026-05-05', 'segment' => ''],
        ]);
        $stored = json_decode((string) Db::fetchOne('SELECT embeds FROM ' . Common::prefixTable('comment') . ' WHERE idcomment = ?', [$comment['id']]), true);

        $this->assertSame('range', $stored[0]['period']);
        $this->assertSame('2026-04-29,2026-05-05', $stored[0]['date']);
        $this->assertTrue($this->api->getEmbed(1, $comment['id'], 0)['available']);
    }

    public function testMentionSuggestionsNeverLeakUsersOfAnotherSite(): void
    {
        $this->as('view2');
        $this->assertSame(['superuser', 'view2'], array_column($this->api->getMentionableUsers(2, self::REF, 'site2-a', ''), 'login'));
    }

    public function testACommentIdOfAnotherSiteIsNotFound(): void
    {
        $comment = $this->addComment('site one');

        foreach (
            [
            fn () => $this->api->updateComment(2, $comment['id'], 'x'),
            fn () => $this->api->deleteComment(2, $comment['id']),
            fn () => $this->api->toggleReaction(2, $comment['id'], 'heart'),
            fn () => $this->api->getEmbed(2, $comment['id'], 0),
            fn () => $this->addComment('reply', 'site2-a', $comment['id'], 2),
            ] as $call
        ) {
            try {
                $call();
                $this->fail('A comment of website 1 was found with idSite=2');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame(Piwik::translate('Comments_ErrorCommentNotFound'), $e->getMessage());
            }
        }
        $this->assertSame(0, $this->thread('site2-a', 'oldest', 2)['total']);
    }

    public function testUnknownReferenceTypesAndReferencesFailingTheirCheckAreRejected(): void
    {
        try {
            $this->api->getComments(1, 'unknown', 'obj-1');
            $this->fail('An unknown reference type was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(Piwik::translate('Comments_ErrorUnknownReferenceType'), $e->getMessage());
        }
        foreach (['missing', 'site2-a', 'bad id!', str_repeat('a', 101)] as $referenceId) {
            try {
                $this->addComment('x', $referenceId);
                $this->fail("The reference $referenceId was accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        $this->as('view1');
        $this->expectException(\Exception::class);
        $this->thread('private-1');
    }

    public function testEmbedsAreValidatedAndFrozen(): void
    {
        $comment = $this->addComment('with reports', 'obj-1', 0, 1, json_encode([
            ['report' => 'VisitsSummary_get', 'metric' => 'nb_visits', 'period' => 'range', 'date' => '2026-04-29,2026-05-05', 'segment' => ''],
            ['report' => 'UserCountry_getCountry', 'metric' => '', 'period' => 'month', 'date' => '2026-05-17', 'segment' => 'browserCode==FF', 'limit' => 3],
        ]));

        $this->assertSame([['index' => 0, 'type' => 'kpi'], ['index' => 1, 'type' => 'table']], $comment['embeds']);
        $stored = json_decode((string) Db::fetchOne('SELECT embeds FROM ' . Common::prefixTable('comment') . ' WHERE idcomment = ?', [$comment['id']]), true);
        $this->assertSame('2026-05-01', $stored[1]['date']);
        $this->assertSame('nb_visits', $stored[1]['metric']);
        $this->assertSame(3, $stored[1]['limit']);
        $this->assertSame('UserCountry', $stored[1]['module']);

        $kpi = $this->api->getEmbed(1, $comment['id'], 0);
        $this->assertTrue($kpi['available']);
        $this->assertSame('kpi', $kpi['type']);
        $this->assertSame('nb_visits', $kpi['sparkline']['columns']);
        $this->assertStringContainsString('category=General_Visitors', $kpi['reportUrl']);

        $table = $this->api->getEmbed(1, $comment['id'], 1);
        $this->assertTrue($table['available']);
        $this->assertSame([], $table['rows']);
        $this->assertSame(['available' => false], $this->api->getEmbed(1, $comment['id'], 2));
    }

    /**
     * @dataProvider getInvalidEmbeds
     * @param mixed $embeds
     */
    public function testInvalidEmbedsAreRejected($embeds): void
    {
        $this->expectException(\Exception::class);
        $this->addComment('bad report', 'obj-1', 0, 1, $embeds);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function getInvalidEmbeds(): array
    {
        $kpi = ['report' => 'VisitsSummary_get', 'metric' => 'nb_visits', 'period' => 'day', 'date' => '2026-05-01', 'segment' => ''];

        return [
            'not JSON' => ['{oops'],
            'too many' => [array_fill(0, 4, $kpi)],
            'unknown report' => [[['report' => 'API_get"><script>', 'period' => 'day', 'date' => '2026-05-01'] + $kpi]],
            'any API method' => [[['report' => 'UsersManager_getUsers'] + $kpi]],
            'a report about all websites' => [[['report' => 'MultiSites_getAll', 'metric' => 'nb_visits'] + $kpi]],
            'unknown metric' => [[['metric' => '<img src=x>'] + $kpi]],
            'bad period' => [[['period' => 'decade'] + $kpi]],
            'bad date' => [[['date' => '2026-13-45'] + $kpi]],
            'bad segment' => [[['segment' => 'notASegment==1'] + $kpi]],
            'limit too high' => [[['report' => 'UserCountry_getCountry', 'limit' => 11] + $kpi]],
            'limit zero' => [[['report' => 'UserCountry_getCountry', 'limit' => 0] + $kpi]],
        ];
    }

    public function testAReportCanBePreviewedBeforeItIsAttached(): void
    {
        $this->as('view1');
        $preview = $this->api->previewEmbed(1, json_encode(['report' => 'UserCountry_getCountry', 'metric' => 'nb_visits', 'period' => 'day', 'date' => '2026-05-01,2026-05-07', 'segment' => '', 'limit' => 3]));

        $this->assertTrue($preview['available']);
        $this->assertSame('table', $preview['type']);
        $this->assertSame([], $preview['rows']);
        $this->assertSame(0, (int) Db::fetchOne('SELECT COUNT(*) FROM ' . Common::prefixTable('comment')));

        try {
            $this->api->previewEmbed(1, ['report' => 'UsersManager_getUsers', 'metric' => 'nb_visits', 'period' => 'day', 'date' => '2026-05-01']);
            $this->fail('A preview of another API method was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(Piwik::translate('Comments_ErrorEmbedReportNotFound'), $e->getMessage());
        }

        foreach (['anonymous', 'view2'] as $login) {
            $this->as($login);
            try {
                $this->api->previewEmbed(1, ['report' => 'VisitsSummary_get', 'metric' => 'nb_visits', 'period' => 'day', 'date' => '2026-05-01']);
                $this->fail("$login could preview a report of website 1");
            } catch (\Exception $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testReportsAboutAllWebsitesAreNotOffered(): void
    {
        $catalog = $this->api->getEmbeddableReports(1, 'day', '2026-05-01');
        $modules = array_unique(array_map(static fn ($report) => explode('_', $report['uniqueId'])[0], $catalog['reports']));

        // M2: only the periods enabled in Matomo's UI can be chosen
        $this->assertSame(array_values((new \Piwik\Period\PeriodValidator())->getPeriodsAllowedForUI()), $catalog['periods']);
        $this->assertContains('VisitsSummary', $modules);
        $this->assertNotContains('MultiSites', $modules);
    }

    public function testAnEmbedThatCanNoLongerBeShownIsUnavailableAndTheCommentStillRenders(): void
    {
        $comment = $this->addComment('report gone');
        $embeds = json_encode([
            ['type' => 'kpi', 'module' => 'NoSuchPlugin', 'action' => 'get', 'parameters' => [], 'metric' => 'nb_visits', 'period' => 'day', 'date' => '2026-05-01', 'segment' => '', 'limit' => null],
            ['type' => 'kpi', 'module' => 'VisitsSummary', 'action' => 'get', 'parameters' => [], 'metric' => 'nb_visits', 'period' => 'day', 'date' => '2026-05-01', 'segment' => 'notASegment==1', 'limit' => null],
            ['type' => 'kpi', 'module' => 'VisitsSummary', 'action' => 'get', 'parameters' => [], 'metric' => 'nb_visits', 'period' => 'day', 'date' => '2026-05-01', 'segment' => '', 'limit' => null],
        ]);
        Db::query('UPDATE ' . Common::prefixTable('comment') . ' SET embeds = ? WHERE idcomment = ?', [$embeds, $comment['id']]);

        $this->assertSame(['available' => false], $this->api->getEmbed(1, $comment['id'], 0));
        $this->assertSame(['available' => false], $this->api->getEmbed(1, $comment['id'], 1));
        $this->assertTrue($this->api->getEmbed(1, $comment['id'], 2)['available']);
        $this->assertSame('report gone', $this->thread()['comments'][0]['contentParts'][0]['text']);
    }

    private function countQueries(callable $call): int
    {
        $before = (int) Db::fetchOne("SELECT VARIABLE_VALUE FROM performance_schema.session_status WHERE VARIABLE_NAME = 'Questions'");
        $call();
        $after = (int) Db::fetchOne("SELECT VARIABLE_VALUE FROM performance_schema.session_status WHERE VARIABLE_NAME = 'Questions'");

        // the two status queries count themselves once
        return $after - $before - 1;
    }
}
