<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Integration;

use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Mail;
use Piwik\Mail\Transport;
use Piwik\Plugins\Comments\Notifications\AfterResponse;
use Piwik\Plugins\Comments\Notifications\RequestFinisher;
use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;
use Piwik\Plugins\Comments\tests\Framework\FakeRequestFinisher;

/**
 * Mention emails are sent after the response (in a web request) over one SMTP connection; a mail failure never
 * affects the saved comment.
 *
 * @group Comments
 * @group CommentsIntegration
 */
class MentionEmailsTest extends CommentsTestCase
{
    private FakeRequestFinisher $finisher;

    /**
     * @var mixed
     */
    private $mailConfig;

    public function setUp(): void
    {
        parent::setUp();
        $this->mailConfig = Config::getInstance()->mail;
        // SMTP, so a connection can be reused (nothing is sent in tests: Test.Mail.send captures the mails)
        Config::getInstance()->mail = ['transport' => 'smtp', 'host' => 'smtp.example.invalid', 'port' => 25] + (array) $this->mailConfig;
    }

    public function tearDown(): void
    {
        Config::getInstance()->mail = $this->mailConfig;
        parent::tearDown();
    }

    public function provideContainerConfig()
    {
        $this->finisher = new FakeRequestFinisher();

        return [RequestFinisher::class => $this->finisher] + parent::provideContainerConfig();
    }

    public function testMentionEmailsAreSentAfterTheResponse(): void
    {
        $mailsWhenFinished = null;
        $this->finisher->onFinish = function () use (&$mailsWhenFinished) {
            $mailsWhenFinished = count($this->mails);
        };

        $this->as('write1');
        $comment = $this->addComment('ping @view1 and @admin1');

        // the API answered: nothing sent yet, one shutdown callback for the request
        $this->assertNotEmpty($comment['id']);
        $this->assertSame([], $this->sentMails());
        $this->assertCount(1, $this->finisher->shutdownCallbacks);
        $this->assertSame(1, StaticContainer::get(AfterResponse::class)->countPending());

        $this->finisher->shutdown();

        $this->assertSame(1, $this->finisher->finished);
        $this->assertSame(0, $mailsWhenFinished, 'the response was completed before the first email');
        $this->assertSame(['view1@example.invalid', 'admin1@example.invalid'], array_column($this->sentMails(), 'to'));
    }

    public function testAnEditAddingAMentionLeavesNothingToSendAfterTheResponse(): void
    {
        $this->as('write1');
        $comment = $this->addComment('ping @view1');
        $this->finisher->shutdown();
        $this->mails = [];

        // F-01: edits never send mention emails
        $this->api->updateComment(1, $comment['id'], 'ping @view1 and @admin1');
        $this->assertSame(0, StaticContainer::get(AfterResponse::class)->countPending());

        $this->finisher->shutdown();
        $this->assertSame([], $this->sentMails());
    }

    public function testTheEmailsOfARequestUseOneSmtpConnection(): void
    {
        $this->as('write1');
        $this->addComment('ping @view1 and @admin1');
        $this->addComment('and @superuser');
        // one shutdown callback for both comments
        $this->assertCount(1, $this->finisher->shutdownCallbacks);

        $this->finisher->shutdown();

        $this->assertCount(3, $this->mails);
        $this->assertCount(1, array_unique(array_map(static fn ($mail) => spl_object_id($mail->getSMTPInstance()), $this->mails)));
        foreach ($this->mails as $mail) {
            $this->assertTrue($mail->SMTPKeepAlive);
        }
    }

    public function testWithoutABatchEveryEmailHasItsOwnConnection(): void
    {
        foreach (['a@example.invalid', 'b@example.invalid'] as $address) {
            $mail = new Mail();
            $mail->setDefaultFromPiwik();
            $mail->addTo($address);
            $mail->setSubject('test');
            $mail->setBodyText('test');
            $mail->send();
        }

        $this->assertCount(2, $this->mails);
        $this->assertFalse($this->mails[0]->SMTPKeepAlive);
        $this->assertNotSame(spl_object_id($this->mails[0]), spl_object_id($this->mails[1]));
    }

    public function testABatchReusesTheMailerButNotTheMailsContent(): void
    {
        StaticContainer::get(Transport::class)->sendBatch(function () {
            foreach (['a', 'b'] as $name) {
                $mail = new Mail();
                $mail->setDefaultFromPiwik();
                $mail->addTo($name . '@example.invalid');
                $mail->setSubject('subject ' . $name);
                $mail->setBodyHtml('<p>html ' . $name . '</p>');
                $mail->setBodyText('text ' . $name);
                $mail->send();
            }
        });

        $mails = $this->sentMails();
        $this->assertSame(['a@example.invalid', 'b@example.invalid'], array_column($mails, 'to'));
        $this->assertSame(['subject a', 'subject b'], array_column($mails, 'subject'));
        $this->assertSame(['text a', 'text b'], array_column($mails, 'text'));
        $this->assertCount(1, $this->mails[1]->getToAddresses());
    }

    public function testAFailingMailTransportAfterTheResponseNeverAffectsTheComment(): void
    {
        $this->failMails = true;
        $this->as('write1');
        $comment = $this->addComment('@view1 still saved');

        $this->finisher->shutdown();

        $this->assertSame([], $this->sentMails());
        $this->assertSame($comment['id'], $this->thread()['comments'][0]['id']);
    }

    public function testOnTheCommandLineEmailsAreSentRightAway(): void
    {
        $this->assertTrue((new RequestFinisher())->runsInline());
    }
}
