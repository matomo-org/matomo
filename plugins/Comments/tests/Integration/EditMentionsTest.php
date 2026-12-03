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
use Piwik\Plugins\Comments\Dao\WatchDao;
use Piwik\Plugins\Comments\Notifications\AfterResponse;
use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;

/**
 * F-01: edits never send mention emails and never make anyone watch the conversation, so removing and re-adding a
 * mention can't send an email per edit past the rate limits. New comments and replies still notify. See the F-01
 * decision in plugins/Comments/docs/REPORT.md.
 *
 * @group Comments
 * @group CommentsIntegration
 */
class EditMentionsTest extends CommentsTestCase
{
    public function testRemovingAndReAddingAMentionSendsNoEmailAndAddsNoWatch(): void
    {
        $this->as('write1');
        $comment = $this->addComment('ping @view1');
        $this->assertSame(['view1@example.invalid'], array_column($this->sentMails(), 'to'));
        $this->mails = [];
        $watches = $this->watches();

        for ($i = 0; $i < 5; $i++) {
            $this->api->updateComment(1, $comment['id'], 'ping nobody');
            $this->api->updateComment(1, $comment['id'], 'ping @view1 again');
        }

        $this->assertSame([], $this->sentMails());
        $this->assertSame($watches, $this->watches());
        $this->assertSame(0, StaticContainer::get(AfterResponse::class)->countPending());
    }

    public function testSeveralEditsAddingNewMentionsSendNoEmailAndAddNoWatch(): void
    {
        $this->as('write1');
        $comment = $this->addComment('no mention yet');
        $this->mails = [];
        $watches = $this->watches();

        $this->api->updateComment(1, $comment['id'], 'ping @view1');
        $this->api->updateComment(1, $comment['id'], 'ping @view1 and @admin1');
        $updated = $this->api->updateComment(1, $comment['id'], 'ping @view1, @admin1 and @superuser')['comment'];

        $this->assertSame([], $this->sentMails());
        $this->assertSame($watches, $this->watches());
        $this->assertSame(['write1'], array_keys($watches));
        foreach (['view1', 'admin1', 'superuser'] as $login) {
            $this->as($login);
            $this->assertFalse($this->thread()['watching'], $login . ' watches after an edit mentioned them');
        }
        // the mentions still show as mentions
        $this->assertSame(['view1', 'admin1', 'superuser'], array_column(array_filter($updated['contentParts'], static fn (array $part): bool => $part['type'] === 'mention'), 'login'));
    }

    public function testAnEditedInMentionDoesNotBringTheUserIntoTheDigest(): void
    {
        $this->startDigest();
        $this->as('write1');
        $comment = $this->addComment('no mention yet');
        $this->api->updateComment(1, $comment['id'], 'now with @view1');

        $this->runDigest();

        $this->assertSame([], $this->sentMails());
    }

    public function testAWatcherMentionedByAnEditBeforeTheDigestGetsNoEmailAboutThatComment(): void
    {
        // the known trade-off documented with the F-01 decision: the digest leaves out comments whose current text
        // mentions the recipient, assuming the mention email was sent
        $this->as('view1');
        $this->api->setWatching(1, self::REF, 'obj-1', 1);
        $this->startDigest();
        $this->as('write1');
        $comment = $this->addComment('no mention yet');
        $this->addComment('another one');
        $this->api->updateComment(1, $comment['id'], 'now with @view1');

        $this->runDigest();

        $mails = $this->sentMails();
        $this->assertSame(['view1@example.invalid'], array_column($mails, 'to'));
        $this->assertStringContainsString('another one', $mails[0]['text']);
        $this->assertStringNotContainsString('now with', $mails[0]['text']);
    }

    public function testNewCommentsAndRepliesWithMentionsStillSendTheMentionEmail(): void
    {
        $this->as('write1');
        $comment = $this->addComment('ping @view1');
        $this->assertSame(['view1@example.invalid'], array_column($this->sentMails(), 'to'));
        $this->mails = [];

        $this->as('admin1');
        $this->addComment('reply for @write1 and @superuser', 'obj-1', $comment['id']);

        $this->assertSame(['write1@example.invalid', 'superuser@example.invalid'], array_column($this->sentMails(), 'to'));
        $this->assertSame(['admin1', 'superuser', 'view1', 'write1'], array_keys($this->watches()));
    }

    /**
     * @return array<string, int> watching per login, for obj-1 on website 1
     */
    private function watches(): array
    {
        $rows = Db::fetchAll(
            'SELECT login, watching FROM ' . Common::prefixTable(WatchDao::TABLE) . ' WHERE idsite = 1 AND reference_id = ? ORDER BY login',
            ['obj-1']
        );

        return array_map('intval', array_column($rows, 'watching', 'login'));
    }
}
