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
 * The hourly email about several new comments in one conversation the recipient watches. Built in the current
 * language, so the caller switches to the recipient's language first.
 */
class CommentDigestEmail extends Mail
{
    /**
     * The most comments quoted; the others are counted ("And 3 more comments.")
     */
    public const MAX_EXCERPTS = 5;

    private string $recipientLogin;

    /**
     * @param array{recipient: string, authors: string, count: int, referenceLabel: string, referenceTitle: string,
     *              siteName: string, entries: array<int, array{author: string, dateTime: string, parentAuthor: ?string,
     *              excerpt: string}>, more: int, commentUrl: string, unwatchUrl: string} $variables
     */
    public function __construct(string $recipientLogin, string $emailAddress, array $variables)
    {
        parent::__construct();

        $this->recipientLogin = $recipientLogin;

        $this->setDefaultFromPiwik();
        $this->addTo($emailAddress);
        $this->setSubject(Piwik::translate('Comments_EmailDigestSubject', [$variables['count'], $variables['referenceTitle']]));
        $this->setWrappedHtmlBody($this->htmlView($variables));
        $this->setBodyText($this->text($variables));
    }

    public function getRecipientLogin(): string
    {
        return $this->recipientLogin;
    }

    /**
     * Who wrote the comments, each once in the order of their first comment: "Sarah Müller", "Sarah Müller and Lukas
     * Weber", "Sarah Müller, Lukas Weber and Anna Rossi", "Sarah Müller, Lukas Weber and 2 others".
     *
     * @param string[] $authors one per comment
     */
    public static function authorsText(array $authors): string
    {
        $authors = array_values(array_unique($authors));
        switch (count($authors)) {
            case 0:
                return '';
            case 1:
                return $authors[0];
            case 2:
                return Piwik::translate('Comments_EmailDigestAuthorsTwo', [$authors[0], $authors[1]]);
            case 3:
                return Piwik::translate('Comments_EmailDigestAuthorsThree', [$authors[0], $authors[1], $authors[2]]);
            default:
                return Piwik::translate('Comments_EmailDigestAuthorsMore', [$authors[0], $authors[1], count($authors) - 2]);
        }
    }

    /**
     * @param array<string, mixed> $variables
     */
    private static function moreText(array $variables): string
    {
        $more = (int) $variables['more'];
        if ($more <= 0) {
            return '';
        }

        return $more === 1 ? Piwik::translate('Comments_EmailDigestOneMore') : Piwik::translate('Comments_EmailDigestMore', [$more]);
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function htmlView(array $variables): View
    {
        $view = new View('@Comments/_commentDigestEmail.twig');
        foreach ($variables as $name => $value) {
            $view->$name = $value;
        }
        $view->moreText = self::moreText($variables);

        return $view;
    }

    /**
     * The plain-text part, with the same content as the HTML part.
     *
     * @param array<string, mixed> $variables
     */
    private function text(array $variables): string
    {
        $lines = [Piwik::translate('Comments_EmailGreeting', [$variables['recipient']]), ''];
        $lines[] = Piwik::translate('Comments_EmailDigestIntro', [
            $variables['authors'],
            $variables['count'],
            $variables['referenceLabel'],
            $variables['referenceTitle'],
            $variables['siteName'],
        ]);

        foreach ($variables['entries'] as $entry) {
            $lines[] = '';
            $lines[] = $entry['author'] . ' · ' . $entry['dateTime'];
            if ($entry['parentAuthor'] !== null) {
                $lines[] = Piwik::translate('Comments_EmailInReplyTo', [$entry['parentAuthor']]);
            }
            foreach (explode("\n", (string) $entry['excerpt']) as $line) {
                $lines[] = '  ' . $line;
            }
        }
        $more = self::moreText($variables);
        if ($more !== '') {
            $lines[] = '';
            $lines[] = $more;
        }

        $lines[] = '';
        $lines[] = Piwik::translate('Comments_EmailViewConversation') . '  →  ' . $variables['commentUrl'];
        $lines[] = '';
        $lines[] = Piwik::translate('Comments_EmailWatchNote');
        $lines[] = Piwik::translate('Comments_StopWatchingConversation') . ': ' . $variables['unwatchUrl'];

        return implode("\n", $lines);
    }
}
