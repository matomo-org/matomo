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
use Piwik\Option;
use Piwik\Plugins\Comments\Notifications\DigestSender;
use Piwik\Plugins\Comments\Tasks;
use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;
use Piwik\Plugins\LanguagesManager\Model as LanguagesModel;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Scheduler\Schedule\Hourly;

/**
 * The hourly email to watchers: one per conversation and recipient, with a cursor in the option table instead of a
 * queue.
 *
 * @group Comments
 * @group CommentsIntegration
 */
class DigestTest extends CommentsTestCase
{
    /**
     * @var mixed
     */
    private $mailConfig;

    public function setUp(): void
    {
        parent::setUp();
        $this->mailConfig = \Piwik\Config::getInstance()->mail;
        foreach (['view1', 'admin1'] as $login) {
            $this->as($login);
            $this->api->setWatching(1, self::REF, 'obj-1', 1);
        }
        $this->startDigest();
    }

    public function tearDown(): void
    {
        \Piwik\Config::getInstance()->mail = $this->mailConfig;
        parent::tearDown();
    }

    public function testTheDigestRunsHourly(): void
    {
        $tasks = StaticContainer::get(Tasks::class);
        $tasks->schedule();

        $digest = array_values(array_filter($tasks->getScheduledTasks(), static fn ($task) => $task->getMethodName() === 'sendWatcherDigests'));
        $this->assertCount(1, $digest);
        $this->assertInstanceOf(Hourly::class, $digest[0]->getScheduledTime());
    }

    public function testPostingSendsWatchersNothingUntilTheDigest(): void
    {
        $this->as('write1');
        $this->addComment('one');
        $this->addComment('two');
        $this->assertSame([], $this->sentMails());

        $this->assertSame(['digests' => 2, 'single' => 0], $this->runDigest());
        $mails = $this->sentMails();
        $this->assertEqualsCanonicalizing(['view1@example.invalid', 'admin1@example.invalid'], array_column($mails, 'to'));
        $this->assertSame('2 new comments on "Test object obj-1 <b>bold</b>"', $mails[0]['subject']);
        $this->assertStringContainsString("write1 added 2 new comments to a conversation you're watching on the test object \"Test object obj-1 <b>bold</b>\" (Site One):", $mails[0]['text']);
        $this->assertStringContainsString("  one\n", $mails[0]['text']);
        $this->assertStringContainsString("  two\n", $mails[0]['text']);
        // oldest first
        $this->assertLessThan(strpos($mails[0]['text'], '  two'), strpos($mails[0]['text'], '  one'));
        $this->assertStringContainsString('View conversation  →  http', $mails[0]['text']);
        $this->assertStringContainsString("You're getting this email because you're watching this conversation. We send at most one email per conversation per hour.", $mails[0]['text']);
        $this->assertStringContainsString('Stop watching this conversation: http', $mails[0]['text']);
        $this->assertStringContainsString('module=Comments&action=unwatch&idSite=1&referenceType=testobject&referenceId=obj-1', $mails[0]['text']);
        $this->assertStringContainsString('Test object obj-1 &lt;b&gt;bold&lt;/b&gt;', $mails[0]['html']);
    }

    public function testTheFirstRunSendsNothingAndNoCommentIsSentTwice(): void
    {
        $this->as('write1');
        $this->addComment('before the first run');
        Option::delete(DigestSender::CURSOR_OPTION);

        $this->assertSame(['digests' => 0, 'single' => 0], $this->runDigest());
        $this->assertSame((string) $this->maxId(), Option::get(DigestSender::CURSOR_OPTION));
        $this->assertSame([], $this->sentMails());

        $this->addComment('after');
        $this->runDigest();
        $this->assertCount(2, $this->sentMails());
        $this->mails = [];

        $this->assertSame(['digests' => 0, 'single' => 0], $this->runDigest());
        $this->assertSame([], $this->sentMails());
    }

    public function testCommentsPostedDuringARunWaitForTheNextOne(): void
    {
        $this->as('write1');
        $this->addComment('in the snapshot');
        $inserted = false;
        EventDispatcher::getInstance()->addObserver('Test.Mail.send', function () use (&$inserted) {
            if (!$inserted) {
                $inserted = true;
                Db::query(
                    'INSERT INTO ' . Common::prefixTable('comment') . " (idsite, reference_type, reference_id, login, content, created_at) VALUES (1, ?, 'obj-1', 'write1', 'during the run', ?)",
                    [self::REF, Date::now()->getDatetime()]
                );
            }
        });

        $this->runDigest();
        $this->assertCount(2, $this->sentMails());
        $this->assertStringNotContainsString('during the run', implode("\n", array_column($this->sentMails(), 'text')));
        $this->mails = [];

        $this->runDigest();
        $this->assertCount(2, $this->sentMails());
        $this->assertStringContainsString('during the run', $this->sentMails()[0]['text']);
    }

    public function testOneEmailPerConversationAndRecipient(): void
    {
        $this->as('view1');
        $this->api->setWatching(1, self::REF, 'obj-2', 1);
        $this->as('write1');
        $this->addComment('a on 1');
        $this->addComment('a on 2', 'obj-2');
        $this->addComment('b on 2', 'obj-2');
        $this->addComment('b on 1');

        $this->runDigest();

        $subjects = [];
        foreach ($this->sentMails() as $mail) {
            $subjects[] = $mail['to'] . ' ' . $mail['subject'];
        }
        sort($subjects);
        $this->assertSame([
            'admin1@example.invalid 2 new comments on "Test object obj-1 <b>bold</b>"',
            'view1@example.invalid 2 new comments on "Test object obj-1 <b>bold</b>"',
            'view1@example.invalid 2 new comments on "Test object obj-2 <b>bold</b>"',
        ], $subjects);
    }

    public function testOwnCommentsMentionsAndDeletedCommentsAreLeftOut(): void
    {
        $this->as('view1');
        $this->addComment('by view1 itself');
        $this->as('write1');
        $this->addComment('mentions @view1');
        $deleted = $this->addComment('deleted before the digest');
        $this->api->deleteComment(1, $deleted['id']);
        $this->addComment('the only one left for view1');
        $this->mails = [];

        $this->runDigest();

        $byRecipient = [];
        foreach ($this->sentMails() as $mail) {
            $byRecipient[$mail['to']] = $mail;
        }
        // view1: one comment left, so the single-comment email
        $this->assertSame('write1 commented on "Test object obj-1 <b>bold</b>"', $byRecipient['view1@example.invalid']['subject']);
        $this->assertStringContainsString('the only one left for view1', $byRecipient['view1@example.invalid']['text']);
        $this->assertStringNotContainsString('deleted before the digest', implode("\n", array_column($this->sentMails(), 'text')));
        // admin1: the three comments that weren't deleted
        $this->assertSame('3 new comments on "Test object obj-1 <b>bold</b>"', $byRecipient['admin1@example.invalid']['subject']);
        $this->assertStringContainsString('view1 and write1 added 3 new comments', $byRecipient['admin1@example.invalid']['text']);
    }

    public function testNothingIsSentWhenNoCommentIsLeft(): void
    {
        $this->as('view1');
        $this->addComment('only my own');
        $this->as('admin1');
        $this->api->setWatching(1, self::REF, 'obj-1', 0);

        $this->assertSame(['digests' => 0, 'single' => 0], $this->runDigest());
        $this->assertSame([], $this->sentMails());
    }

    public function testTheSingleCommentEmailForAReplyHasTheNewFooter(): void
    {
        $this->as('admin1');
        $this->api->setWatching(1, self::REF, 'obj-1', 0);
        $this->as('superuser');
        $top = $this->addComment('question');
        $this->runDigest();
        $this->mails = [];

        $this->as('write1');
        $this->addComment('answer', 'obj-1', $top['id']);
        $this->runDigest();

        // to view1 and to the super user (watching since the question), one comment each: the single-comment email
        $mails = $this->sentMails();
        $this->assertEqualsCanonicalizing(['view1@example.invalid', 'superuser@example.invalid'], array_column($mails, 'to'));
        $this->assertSame('write1 replied in "Test object obj-1 <b>bold</b>"', $mails[0]['subject']);
        $this->assertStringContainsString('In reply to superuser:', $mails[0]['text']);
        $this->assertStringContainsString("You're getting this email because you're watching this conversation. We send at most one email per conversation per hour.", $mails[0]['text']);
    }

    public function testAtMostFiveExcerptsThenTheRestIsCounted(): void
    {
        $this->as('write1');
        for ($i = 1; $i <= 7; $i++) {
            $this->addComment('comment number ' . $i);
        }
        $this->runDigest();
        $text = $this->sentMails()[0]['text'];

        $this->assertStringContainsString('comment number 5', $text);
        $this->assertStringNotContainsString('comment number 6', $text);
        $this->assertStringContainsString('And 2 more comments.', $text);
        $this->assertStringContainsString('7 new comments', $this->sentMails()[0]['subject']);
        $this->mails = [];

        for ($i = 1; $i <= 6; $i++) {
            $this->addComment('again ' . $i);
        }
        $this->runDigest();
        $this->assertStringContainsString('And 1 more comment.', $this->sentMails()[0]['text']);
    }

    public function testRepliesAreMarkedAndAuthorsAreListed(): void
    {
        $model = new UsersModel();
        foreach (['author3', 'author4'] as $login) {
            $model->addUser($login, password_hash('x', PASSWORD_DEFAULT), $login . '@example.invalid', Date::now()->getDatetime());
            $model->addUserAccess($login, 'view', [1]);
        }
        $this->as('write1');
        $top = $this->addComment('top');
        $this->as('superuser');
        $this->addComment('a reply', 'obj-1', $top['id']);
        $this->as('author3');
        $this->addComment('third author');
        $this->as('author4');
        $this->addComment('fourth author');

        $this->runDigest();
        $text = $this->sentMails()[0]['text'];

        $this->assertStringContainsString('write1, superuser and 2 others added 4 new comments', $text);
        $this->assertMatchesRegularExpression("/superuser · [^\\n]+\\nIn reply to write1:\\n  a reply/", $text);
    }

    public function testEachDigestIsInTheRecipientsLanguage(): void
    {
        (new LanguagesModel())->setLanguageForUser('view1', 'de');
        $this->as('write1');
        $this->addComment('eins');
        $this->addComment('zwei');

        $this->runDigest();

        $languages = array_combine(array_column($this->sentMails(), 'to'), $this->mailLanguages);
        ksort($languages);
        $this->assertSame(['admin1@example.invalid' => 'en', 'view1@example.invalid' => 'de'], $languages);
    }

    public function testAccessIsCheckedWhenTheDigestIsSent(): void
    {
        $this->as('write1');
        $this->addComment('one');
        $this->addComment('two');
        (new UsersModel())->removeUserAccess('view1', 'view', [1]);

        $this->runDigest();

        $this->assertSame(['admin1@example.invalid'], array_column($this->sentMails(), 'to'));
    }

    public function testObjectsTheRecipientMayNotSeeAreLeftOut(): void
    {
        $this->as('superuser');
        $this->api->setWatching(1, self::REF, 'private-1', 1);
        // (view1 can't open it, so can't watch it through the API: as if it had been possible before)
        StaticContainer::get(\Piwik\Plugins\Comments\Dao\WatchDao::class)->set(1, self::REF, 'private-1', 'view1', true);
        $model = new UsersModel();
        $model->addUser('super2', password_hash('x', PASSWORD_DEFAULT), 'super2@example.invalid', Date::now()->getDatetime());
        $model->setSuperUserAccess('super2', true);
        $this->as('super2');
        $this->addComment('secret one', 'private-1');
        $this->addComment('secret two', 'private-1');

        $this->runDigest();

        $this->assertSame(['superuser@example.invalid'], array_column($this->sentMails(), 'to'));
    }

    public function testAFailingTransportIsLoggedAndTheCommentsAreNotSentAgain(): void
    {
        $this->as('write1');
        $this->addComment('one');
        $this->addComment('two');
        $this->failMails = true;

        $this->assertSame(['digests' => 0, 'single' => 0], $this->runDigest());

        $this->failMails = false;
        $this->assertSame(['digests' => 0, 'single' => 0], $this->runDigest());
        $this->assertSame([], $this->sentMails());
    }

    public function testADigestRunUsesOneSmtpConnection(): void
    {
        \Piwik\Config::getInstance()->mail = ['transport' => 'smtp', 'host' => 'smtp.example.invalid', 'port' => 25] + \Piwik\Config::getInstance()->mail;
        $this->as('view1');
        $this->api->setWatching(1, self::REF, 'obj-2', 1);
        $this->as('write1');
        foreach (['obj-1', 'obj-1', 'obj-2', 'obj-2'] as $referenceId) {
            $this->addComment('to ' . $referenceId, $referenceId);
        }

        $this->runDigest();

        $this->assertCount(3, $this->mails);
        $connections = array_unique(array_map(static fn ($mail) => spl_object_id($mail->getSMTPInstance()), $this->mails));
        $this->assertCount(1, $connections);
        foreach ($this->mails as $mail) {
            $this->assertTrue($mail->SMTPKeepAlive);
        }
    }

    private function maxId(): int
    {
        return (int) Db::fetchOne('SELECT MAX(idcomment) FROM ' . Common::prefixTable('comment'));
    }
}
