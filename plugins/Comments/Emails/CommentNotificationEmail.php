<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\Emails;

use Piwik\Mail;
use Piwik\Piwik;
use Piwik\View;

/**
 * An email about a comment: "you were mentioned" or "new comment in a conversation you watch". Built in the current
 * language, so the caller switches to the recipient's language first.
 */
class CommentNotificationEmail extends Mail
{
    public const TYPE_MENTION = 'mention';
    public const TYPE_COMMENT = 'comment';

    private string $type;

    private string $recipientLogin;

    /**
     * @param array{author: string, recipient: string, referenceLabel: string, referenceTitle: string, isWatching: bool,
     *              siteName: string, excerpt: string, commentUrl: string, unwatchUrl: string, parentAuthor: ?string} $variables
     */
    public function __construct(string $type, string $recipientLogin, string $emailAddress, array $variables)
    {
        parent::__construct();

        $this->type = $type;
        $this->recipientLogin = $recipientLogin;

        $this->setDefaultFromPiwik();
        $this->addTo($emailAddress);
        $this->setSubject($this->subject($variables));
        $this->setWrappedHtmlBody($this->htmlView($variables));
        $this->setBodyText($this->text($variables));
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getRecipientLogin(): string
    {
        return $this->recipientLogin;
    }

    /**
     * @param array<string, string|bool|null> $variables
     */
    private function subject(array $variables): string
    {
        if ($this->type === self::TYPE_MENTION) {
            return Piwik::translate('Comments_EmailMentionSubject', [$variables['author'], $variables['referenceTitle']]);
        }
        if ($variables['parentAuthor'] !== null) {
            return Piwik::translate('Comments_EmailReplySubject', [$variables['author'], $variables['referenceTitle']]);
        }

        return Piwik::translate('Comments_EmailCommentSubject', [$variables['author'], $variables['referenceTitle']]);
    }

    /**
     * @param array<string, string|bool|null> $variables
     */
    private function htmlView(array $variables): View
    {
        $view = new View('@Comments/_commentNotificationEmail.twig');
        $view->isMention = $this->type === self::TYPE_MENTION;
        $view->watchNote = $this->watchNote($variables);
        foreach ($variables as $name => $value) {
            $view->$name = $value;
        }

        return $view;
    }

    /**
     * The plain-text part, with the same content as the HTML part.
     *
     * @param array<string, string|bool|null> $variables
     */
    private function text(array $variables): string
    {
        $lines = [Piwik::translate('Comments_EmailGreeting', [$variables['recipient']]), ''];

        if ($this->type === self::TYPE_MENTION) {
            $lines[] = Piwik::translate('Comments_EmailMentionIntro', [$variables['author'], $variables['referenceLabel'], $variables['referenceTitle'], $variables['siteName']]);
        } else {
            $lines[] = Piwik::translate('Comments_EmailCommentIntro', [$variables['author'], $variables['referenceLabel'], $variables['referenceTitle'], $variables['siteName']]);
            if ($variables['parentAuthor'] !== null) {
                $lines[] = '';
                $lines[] = Piwik::translate('Comments_EmailInReplyTo', [$variables['parentAuthor']]);
            }
        }

        $lines[] = '';
        foreach (explode("\n", (string) $variables['excerpt']) as $line) {
            $lines[] = '  ' . $line;
        }
        $lines[] = '';
        $lines[] = ($this->type === self::TYPE_MENTION ? Piwik::translate('Comments_EmailViewAndReply') : Piwik::translate('Comments_EmailViewConversation'))
            . '  →  ' . $variables['commentUrl'];
        $lines[] = '';
        $lines[] = $this->watchNote($variables);
        if (!empty($variables['isWatching'])) {
            $lines[] = Piwik::translate('Comments_StopWatchingConversation') . ': ' . $variables['unwatchUrl'];
        }

        return implode("\n", $lines);
    }

    /**
     * Why the recipient gets the email. A mentioned user who stopped watching the conversation keeps it that way.
     *
     * @param array<string, mixed> $variables
     */
    private function watchNote(array $variables): string
    {
        if ($this->type !== self::TYPE_MENTION) {
            return Piwik::translate('Comments_EmailWatchNote');
        }

        return empty($variables['isWatching'])
            ? Piwik::translate('Comments_EmailMentionNotWatchingNote')
            : Piwik::translate('Comments_EmailMentionWatchNote');
    }
}
