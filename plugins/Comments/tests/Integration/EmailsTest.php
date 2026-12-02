<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Integration;

use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;
use Piwik\Plugins\LanguagesManager\Model as LanguagesModel;
use Piwik\Plugins\UsersManager\Model as UsersModel;

/**
 * The emails about comments, captured instead of sent.
 *
 * @group Comments
 * @group CommentsIntegration
 */
class EmailsTest extends CommentsTestCase
{
    public function testAMentionSendsTheMentionEmailAndWatchesTheConversation(): void
    {
        $this->as('write1');
        $comment = $this->addComment("Can you check this, @view1?\nThanks");

        $mails = $this->sentMails();
        $this->assertCount(1, $mails);
        $this->assertSame('view1@example.invalid', $mails[0]['to']);
        $this->assertSame('write1 mentioned you in "Test object obj-1 <b>bold</b>"', $mails[0]['subject']);
        $this->assertStringContainsString('Hi view1,', $mails[0]['text']);
        $this->assertStringContainsString('write1 mentioned you in a comment on the test object "Test object obj-1 <b>bold</b>" (Site One):', $mails[0]['text']);
        $this->assertStringContainsString("  Can you check this, @view1?\n  Thanks", $mails[0]['text']);
        $this->assertStringContainsString('View and reply  →  http', $mails[0]['text']);
        $this->assertStringContainsString('testObject=obj-1&comment=' . $comment['id'], $mails[0]['text']);
        $this->assertStringContainsString('module=Comments&action=unwatch&idSite=1&referenceType=testobject&referenceId=obj-1', $mails[0]['text']);
        $this->assertStringContainsString("You were mentioned, so you're now watching", $mails[0]['text']);

        // user content is escaped in the HTML part
        $this->assertStringContainsString('Test object obj-1 &lt;b&gt;bold&lt;/b&gt;', $mails[0]['html']);
        $this->assertStringNotContainsString('<b>bold</b>', $mails[0]['html']);

        $this->as('view1');
        $this->assertTrue($this->thread()['watching']);
    }

    public function testPostingOnlySendsMentionEmailsWatchersGetTheDigest(): void
    {
        foreach (['view1', 'admin1', 'write1'] as $login) {
            $this->as($login);
            $this->api->setWatching(1, self::REF, 'obj-1', 1);
        }
        $this->startDigest();

        $this->as('write1');
        $this->addComment('Hello @admin1');

        $mails = $this->sentMails();
        $this->assertSame(['admin1@example.invalid'], array_column($mails, 'to'));
        $this->assertSame('write1 mentioned you in "Test object obj-1 <b>bold</b>"', $mails[0]['subject']);
        $this->assertStringContainsString("You were mentioned, so you're now watching this conversation. We'll send you at most one email per hour about new comments in it.", $mails[0]['text']);
        $this->mails = [];

        // the author and the mentioned user are left out of the digest
        $this->runDigest();
        $mails = $this->sentMails();
        $this->assertSame(['view1@example.invalid'], array_column($mails, 'to'));
        $this->assertSame('write1 commented on "Test object obj-1 <b>bold</b>"', $mails[0]['subject']);
        $this->assertStringContainsString("You're getting this email because you're watching this conversation. We send at most one email per conversation per hour.", $mails[0]['text']);
    }

    public function testAReplyEmailNamesTheParentAuthor(): void
    {
        $this->as('view1');
        $top = $this->addComment('Question');
        $this->startDigest();

        $this->as('write1');
        $this->addComment('Answer', 'obj-1', $top['id']);
        $this->assertSame([], $this->sentMails());

        $this->runDigest();
        $mails = $this->sentMails();
        $this->assertCount(1, $mails);
        $this->assertSame('view1@example.invalid', $mails[0]['to']);
        $this->assertSame('write1 replied in "Test object obj-1 <b>bold</b>"', $mails[0]['subject']);
        $this->assertStringContainsString('In reply to view1:', $mails[0]['text']);
    }

    public function testNoEmailForUsersWhoLostAccessStoppedWatchingOrAreNotAllowedToSeeTheObject(): void
    {
        foreach (['view1', 'removed', 'admin1'] as $login) {
            $this->as($login);
            $this->api->setWatching(1, self::REF, 'obj-1', 1);
        }
        $this->as('admin1');
        $this->api->setWatching(1, self::REF, 'obj-1', 0);
        (new UsersModel())->removeUserAccess('removed', 'view', [1]);
        $this->startDigest();

        $this->as('write1');
        $this->addComment('hi @removed @view2 @admin1');

        // removed lost access, view2 never had it, admin1 stopped watching but is mentioned (mentions always notify)
        $this->assertSame(['admin1@example.invalid'], array_column($this->sentMails(), 'to'));

        // a stopped watcher is not watching again automatically after being mentioned, and the email says so
        $this->as('admin1');
        $this->assertFalse($this->thread()['watching']);
        $toAdmin = $this->sentMails()[0];
        $this->assertStringContainsString('You stopped watching this conversation, so you only get an email when someone mentions you.', $toAdmin['text']);
        $this->assertStringNotContainsString('module=Comments&action=unwatch', $toAdmin['text']);

        // the digest: view1 only (removed has no access, admin1 doesn't watch)
        $this->mails = [];
        $this->runDigest();
        $this->assertSame(['view1@example.invalid'], array_column($this->sentMails(), 'to'));
    }

    public function testTheObjectsOwnVisibilityCheckIsAppliedToRecipients(): void
    {
        $this->as('superuser');
        $this->addComment('secret for @view1 and @admin1', 'private-1');

        $this->assertSame([], $this->sentMails());
    }

    public function testNoEmailsForReactionsDeletionsOrEditsWithoutNewMentions(): void
    {
        $this->as('view1');
        $this->api->setWatching(1, self::REF, 'obj-1', 1);
        $this->as('write1');
        $comment = $this->addComment('first @view1');
        $this->mails = [];

        $this->api->updateComment(1, $comment['id'], 'first @view1 edited');
        $this->as('view1');
        $this->api->toggleReaction(1, $comment['id'], 'heart');
        $this->as('write1');
        $this->api->deleteComment(1, $comment['id']);

        $this->assertSame([], $this->sentMails());
    }

    public function testAMentionAddedWhileEditingOnlyEmailsTheNewlyMentionedUser(): void
    {
        foreach (['view1', 'admin1'] as $login) {
            $this->as($login);
            $this->api->setWatching(1, self::REF, 'obj-1', 1);
        }
        $this->as('write1');
        $comment = $this->addComment('ping @view1');
        $this->mails = [];

        $this->api->updateComment(1, $comment['id'], 'ping @view1 and @superuser');

        $mails = $this->sentMails();
        $this->assertSame(['superuser@example.invalid'], array_column($mails, 'to'));
        $this->assertSame('write1 mentioned you in "Test object obj-1 <b>bold</b>"', $mails[0]['subject']);
    }

    public function testEmailsAreWrittenInTheRecipientsLanguage(): void
    {
        (new LanguagesModel())->setLanguageForUser('view1', 'de');
        $this->as('write1');
        $this->addComment('Hallo @view1 und @admin1', 'obj-1', 0, 1, [[
            'report' => 'VisitsSummary_get', 'metric' => 'nb_visits', 'period' => 'month', 'date' => '2026-05-06', 'segment' => '',
        ]]);

        $mails = $this->sentMails();
        $this->assertSame(['view1@example.invalid', 'admin1@example.invalid'], array_column($mails, 'to'));
        // each email is written in its recipient's language (the Comments texts come in German from Weblate)
        $this->assertSame(['de', 'en'], $this->mailLanguages);
        // attached reports are never named in emails (B2), so no date either
        $this->assertStringContainsString('[Attached report]', $mails[0]['text']);
        // the author's language is restored afterwards
        $this->assertSame('en', \Piwik\Container\StaticContainer::get(\Piwik\Translation\Translator::class)->getCurrentLanguage());
    }

    public function testTheExcerptIsShortAndCountsAttachedReportsWithoutNamingThem(): void
    {
        $this->as('write1');
        $this->addComment('@view1 ' . str_repeat('lorem ipsum ', 100), 'obj-1', 0, 1, [[
            'report' => 'VisitsSummary_get', 'metric' => 'nb_visits', 'period' => 'day', 'date' => '2026-05-06', 'segment' => '',
        ]]);

        $text = $this->sentMails()[0]['text'];
        $this->assertStringContainsString('  @view1 lorem ipsum', $text);
        $this->assertStringContainsString('…', $text);
        $this->assertStringContainsString('[Attached report]', $text);
        $this->assertStringNotContainsString('Visits Summary', $text);
        $this->assertStringNotContainsString(str_repeat('lorem ipsum ', 60), $text);
    }

    public function testAFailingMailTransportNeverFailsTheComment(): void
    {
        $this->failMails = true;
        $this->as('write1');
        $comment = $this->addComment('@view1 still saved');

        $this->assertSame([], $this->sentMails());
        $this->assertSame($comment['id'], $this->thread()['comments'][0]['id']);
    }
}
