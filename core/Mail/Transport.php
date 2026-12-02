<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Mail;

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Exception\DI\DependencyException;
use Piwik\Exception\DI\NotFoundException;
use Piwik\Mail;
use Piwik\Piwik;

class Transport
{
    /**
     * @var PHPMailer|null the mailer reused while a batch is sent, see sendBatch()
     */
    private $batchMailer = null;

    /**
     * @var int how many sendBatch() calls are running (they can be nested)
     */
    private $batchDepth = 0;

    /**
     * Sends the mails that the callback sends (with Mail::send()) over one SMTP connection, instead of one connection
     * per mail, and closes it at the end. Without SMTP (e.g. PHP's mail()), mails are sent as usual.
     *
     * @param callable $sendMails sends the mails
     * @return mixed what the callback returns
     */
    public function sendBatch(callable $sendMails)
    {
        $this->batchDepth++;
        try {
            return $sendMails();
        } finally {
            $this->batchDepth--;
            if ($this->batchDepth === 0 && $this->batchMailer !== null) {
                $this->batchMailer->smtpClose();
                $this->batchMailer = null;
            }
        }
    }

    /**
     * Sends the given mail
     *
     * @return bool
     * @throws DependencyException
     * @throws PHPMailerException
     * @throws NotFoundException
     */
    public function send(Mail $mail)
    {
        $phpMailer = $this->batchDepth > 0 ? $this->getBatchMailer() : new PHPMailer(true);

        //check self-signed config in mail
        $phpMailer->SMTPOptions = [
            'ssl' => [
                'verify_peer'       => (int)Config::getInstance()->mail['ssl_verify_peer'],
                'verify_peer_name'  => (int)Config::getInstance()->mail['ssl_verify_peer_name'],
                'allow_self_signed' => Config::getInstance()->mail['ssl_disallow_self_signed'] == "1" ? 0 : 1,
            ],
        ];

        PHPMailer::$validator = 'pcre8';
        $phpMailer->CharSet = PHPMailer::CHARSET_UTF8;
        $phpMailer->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
        $phpMailer->XMailer = ' ';
        // avoid triggering automated (vacation) responses
        $phpMailer->addCustomHeader('Auto-Submitted', 'yes');
        PHPMailer::setLanguage(StaticContainer::get('Piwik\Translation\Translator')->getCurrentLanguage());
        $this->initSmtpTransport($phpMailer);

        if ($mail->isSmtpDebugEnabled()) {
            $phpMailer->SMTPDebug = SMTP::DEBUG_SERVER;
        }

        $phpMailer->Subject = $mail->getSubject();

        $htmlContent = $mail->getBodyHtml();
        $textContent = $mail->getBodyText();

        if (!empty($htmlContent)) {
            $phpMailer->msgHTML($htmlContent);

            if (!empty($textContent)) {
                $phpMailer->AltBody = $textContent;
            }
        } else {
            $phpMailer->Body = $textContent;
        }

        $phpMailer->setFrom($mail->getFrom(), $mail->getFromName());

        foreach ($mail->getRecipients() as $address => $name) {
            $phpMailer->addAddress($address, $name);
        }

        foreach ($mail->getBccs() as $address => $name) {
            $phpMailer->addBCC($address, $name);
        }

        foreach ($mail->getReplyTos() as $address => $name) {
            $phpMailer->addReplyTo($address, $name);
        }

        foreach ($mail->getAttachments() as $attachment) {
            if (!empty($attachment['cid'])) {
                $phpMailer->addStringEmbeddedImage(
                    $attachment['content'],
                    $attachment['cid'],
                    $attachment['filename'],
                    PHPMailer::ENCODING_BASE64,
                    $attachment['mimetype']
                );
            } else {
                $phpMailer->addStringAttachment(
                    $attachment['content'],
                    $attachment['filename'],
                    PHPMailer::ENCODING_BASE64,
                    $attachment['mimetype']
                );
            }
        }

        if (defined('PIWIK_TEST_MODE')) { // hack
            /**
             * @ignore
             * @internal
             */
            // (a copy in a batch: the batch's mailer is reused for the next mail; the copy shares its SMTP connection)
            Piwik::postTestEvent("Test.Mail.send", array($this->batchDepth > 0 ? clone $phpMailer : $phpMailer));
            return true;
        }

        return $phpMailer->send();
    }

    /**
     * The mailer of the running batch, emptied for the next mail: its SMTP connection stays open (SMTPKeepAlive)
     */
    private function getBatchMailer(): PHPMailer
    {
        if ($this->batchMailer === null) {
            $this->batchMailer = new PHPMailer(true);
            $this->batchMailer->SMTPKeepAlive = true;
            // created now, so copies of the mailer share it
            $this->batchMailer->getSMTPInstance();

            return $this->batchMailer;
        }

        $phpMailer = $this->batchMailer;
        $phpMailer->clearAllRecipients();
        $phpMailer->clearReplyTos();
        $phpMailer->clearAttachments();
        $phpMailer->clearCustomHeaders();
        $phpMailer->isHTML(false);
        $phpMailer->Subject = '';
        $phpMailer->Body = '';
        $phpMailer->AltBody = '';
        $phpMailer->MessageDate = '';
        $phpMailer->SMTPDebug = SMTP::DEBUG_OFF;

        return $phpMailer;
    }

    /**
     * @return void
     */
    private function initSmtpTransport(PHPMailer $phpMailer)
    {
        $mailConfig = Config::getInstance()->mail;

        if (
            empty($mailConfig['host'])
            || $mailConfig['transport'] != 'smtp'
        ) {
            return;
        }

        $phpMailer->isSMTP();

        if (!empty($mailConfig['type'])) {
            $phpMailer->SMTPAuth = true;
            $phpMailer->AuthType = strtoupper($mailConfig['type']);
        }

        if (!empty($mailConfig['username'])) {
            $phpMailer->Username = $mailConfig['username'];
        }

        if (!empty($mailConfig['password'])) {
            $phpMailer->Password = $mailConfig['password'];
        }

        if (!empty($mailConfig['encryption'])) {
            if (strtolower($mailConfig['encryption']) === 'none') {
                $phpMailer->SMTPAutoTLS = false; // force using no encryption
            } else {
                $phpMailer->SMTPSecure = $mailConfig['encryption'];
            }
        }

        if (!empty($mailConfig['port'])) {
            $phpMailer->Port = $mailConfig['port'];
        }

        $phpMailer->Host = trim($mailConfig['host']);
    }
}
