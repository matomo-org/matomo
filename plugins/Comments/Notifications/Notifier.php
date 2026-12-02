<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\Notifications;

use Piwik\Container\StaticContainer;
use Piwik\Mail\Transport;
use Piwik\Plugins\Comments\CommentFormatter;
use Piwik\Plugins\Comments\Content\ContentParser;
use Piwik\Plugins\Comments\Dao\WatchDao;
use Piwik\Plugins\Comments\Emails\CommentDigestEmail;
use Piwik\Plugins\Comments\Emails\CommentNotificationEmail;
use Piwik\Plugins\Comments\ReferenceType;
use Piwik\Plugins\Comments\SiteUsers;
use Piwik\Plugins\LanguagesManager\API as LanguagesManagerApi;
use Piwik\Plugins\LanguagesManager\Model as LanguagesManagerModel;
use Piwik\Piwik;
use Piwik\SettingsPiwik;
use Piwik\Site;
use Piwik\Translation\Translator;
use Piwik\Url;
use Psr\Log\LoggerInterface;

/**
 * Sends the emails about comments:
 *
 * - mention emails, for a new comment or the mentions an edit adds, after the response was sent (AfterResponse);
 * - for the hourly digest (DigestSender): the single-comment email and the digest of several comments.
 *
 * The emails of one batch go over one SMTP connection. Nothing here may make saving a comment fail: every error is
 * logged and swallowed; nothing is retried.
 */
class Notifier
{
    public const EXCERPT_LENGTH = 500;

    private WatchDao $watchDao;

    private SiteUsers $siteUsers;

    private ContentParser $parser;

    private RecipientCalculator $calculator;

    private Translator $translator;

    private LoggerInterface $logger;

    private AfterResponse $afterResponse;

    public function __construct(
        WatchDao $watchDao,
        SiteUsers $siteUsers,
        ContentParser $parser,
        RecipientCalculator $calculator,
        Translator $translator,
        LoggerInterface $logger,
        AfterResponse $afterResponse
    ) {
        $this->watchDao = $watchDao;
        $this->siteUsers = $siteUsers;
        $this->parser = $parser;
        $this->calculator = $calculator;
        $this->translator = $translator;
        $this->logger = $logger;
        $this->afterResponse = $afterResponse;
    }

    /**
     * Sends the mention emails of a saved comment after the response (right away on the command line). Watchers get
     * new comments in the hourly digest instead.
     *
     * @param array<string, mixed> $comment the stored comment
     * @param string[] $mentioned the users the comment mentions (for an edit: only the new ones)
     */
    public function notifyMentions(int $idSite, ReferenceType $type, string $referenceId, array $comment, array $mentioned): void
    {
        if (empty($mentioned)) {
            return;
        }
        $this->afterResponse->run(function () use ($idSite, $type, $referenceId, $comment, $mentioned): void {
            $this->sendMentionEmails($idSite, $type, $referenceId, $comment, $mentioned);
        });
    }

    /**
     * @param array<string, mixed> $comment
     * @param string[] $mentioned
     * @return string[] who was sent the email (tests, logs)
     */
    public function sendMentionEmails(int $idSite, ReferenceType $type, string $referenceId, array $comment, array $mentioned): array
    {
        $sent = [];

        try {
            // Read access once more right before sending: it may have changed since the mentions were resolved. The
            // access table is Matomo's record of other users' access (see SiteUsers::withAccess()); the
            // Access.modifyUserAccess event only adjusts the current request's user.
            $this->siteUsers->reset();
            $users = $this->siteUsers->withAccess($idSite);
            $recipients = $this->calculator->compute((string) $comment['login'], $mentioned, [], $this->canReceive($users, $idSite, $type, $referenceId), false);
            if (empty($recipients['mention'])) {
                return $sent;
            }

            $context = $this->context($idSite, $type, $referenceId, $comment);
            $this->inOneConnection(function () use ($recipients, $users, $context, &$sent): void {
                foreach ($recipients['mention'] as $login) {
                    if ($this->send(CommentNotificationEmail::TYPE_MENTION, $login, $users[$login]['email'], $users[$login]['registered'], $context, null)) {
                        $sent[] = $login;
                    }
                }
            });
        } catch (\Throwable $e) {
            $this->logger->error('Comments: could not send the emails about comment {idComment}: {exception}', [
                'idComment' => $comment['idcomment'] ?? '',
                'exception' => $e,
            ]);
        }

        return $sent;
    }

    /**
     * The email about one new comment in a conversation the recipient watches (from the digest, when only one
     * comment is new for them).
     *
     * @param array{login: string, email: string, registered: ?string} $recipient
     * @param array<string, mixed> $comment the stored comment
     * @param string|null $parentAuthor for a reply, the author of the comment it replies to ('' for a deleted user)
     */
    public function sendCommentEmail(array $recipient, int $idSite, ReferenceType $type, string $referenceId, array $comment, ?string $parentAuthor): bool
    {
        return $this->send(CommentNotificationEmail::TYPE_COMMENT, $recipient['login'], $recipient['email'], $recipient['registered'], $this->context($idSite, $type, $referenceId, $comment), $parentAuthor);
    }

    /**
     * The digest of several new comments in a conversation the recipient watches, oldest first.
     *
     * @param array{login: string, email: string, registered: ?string} $recipient
     * @param array<int, array{comment: array<string, mixed>, parentAuthor: ?string}> $items
     */
    public function sendDigestEmail(array $recipient, int $idSite, ReferenceType $type, string $referenceId, array $items): bool
    {
        $login = $recipient['login'];
        $previousLanguage = $this->translator->getCurrentLanguage();

        try {
            $this->translator->setCurrentLanguage($this->languageOf($login));

            $deletedUser = Piwik::translate('Comments_DeletedUser');
            $displayName = static fn (string $name): string => $name === '' ? $deletedUser : $name;
            $timezone = Site::getTimezoneFor($idSite);
            $pattern = CommentFormatter::shortDateTimePattern();
            $first = $this->context($idSite, $type, $referenceId, $items[0]['comment']);

            $entries = [];
            $authors = [];
            foreach ($items as $item) {
                $context = $this->context($idSite, $type, $referenceId, $item['comment']);
                $authors[] = $displayName((string) $context['author']);
                $entries[] = [
                    'author' => $displayName((string) $context['author']),
                    'dateTime' => CommentFormatter::formatSiteDateTime((string) $item['comment']['created_at'], $timezone, $pattern),
                    'parentAuthor' => $item['parentAuthor'] === null ? null : $displayName($item['parentAuthor']),
                    'excerpt' => $this->excerpt($context, $displayName),
                ];
            }

            $email = new CommentDigestEmail($login, $recipient['email'], [
                'recipient' => $login,
                'authors' => CommentDigestEmail::authorsText($authors),
                'count' => count($items),
                'referenceLabel' => $type->getLabel(),
                'referenceTitle' => $type->getTitle($idSite, $referenceId),
                'siteName' => (string) $first['siteName'],
                'entries' => array_slice($entries, 0, CommentDigestEmail::MAX_EXCERPTS),
                'more' => max(0, count($entries) - CommentDigestEmail::MAX_EXCERPTS),
                'commentUrl' => (string) $first['commentUrl'],
                'unwatchUrl' => (string) $first['unwatchUrl'],
            ]);
            $email->send();

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Comments: could not send the digest email to {login}: {exception}', [
                'login' => $login,
                'exception' => $e,
            ]);

            return false;
        } finally {
            $this->translator->setCurrentLanguage($previousLanguage);
        }
    }

    /**
     * Sends the emails the callback sends over one SMTP connection.
     *
     * @return mixed what the callback returns
     */
    public function inOneConnection(callable $sendEmails)
    {
        return StaticContainer::get(Transport::class)->sendBatch($sendEmails);
    }

    /**
     * Who may get an email about the object: access to the website (Matomo's access table, read just now), an email
     * address, and the reference type's own rule.
     *
     * @param array<string, array{login: string, email: string, registered: ?string}> $users
     * @return callable(string): bool
     */
    public function canReceive(array $users, int $idSite, ReferenceType $type, string $referenceId): callable
    {
        return static function (string $login) use ($users, $idSite, $type, $referenceId): bool {
            return isset($users[$login]) && $users[$login]['email'] !== ''
                && $type->isVisibleToUser($idSite, $referenceId, $login);
        };
    }

    /**
     * What every email about this comment shares, computed once.
     *
     * @param array<string, mixed> $comment
     * @return array<string, mixed>
     */
    private function context(int $idSite, ReferenceType $type, string $referenceId, array $comment): array
    {
        $url = $type->getUrl($idSite, $referenceId);

        $embeds = [];
        foreach ((array) json_decode((string) ($comment['embeds'] ?? ''), true) as $embed) {
            if (is_array($embed)) {
                $embeds[] = $embed;
            }
        }

        return [
            'idSite' => $idSite,
            'type' => $type,
            'referenceId' => $referenceId,
            'author' => (string) $comment['login'],
            'content' => (string) $comment['content'],
            'embeds' => $embeds,
            'siteName' => Site::getNameFor($idSite),
            'commentUrl' => self::commentUrl($url, (int) $comment['idcomment']),
            'unwatchUrl' => SettingsPiwik::getPiwikUrl() . 'index.php?' . Url::getQueryStringFromParameters([
                'module' => 'Comments',
                'action' => 'unwatch',
                'idSite' => $idSite,
                'referenceType' => $type->getId(),
                'referenceId' => $referenceId,
            ]),
        ];
    }

    /**
     * Whether the recipient watches the conversation (a watch stored before the account was created belongs to a
     * deleted account with the same login).
     *
     * @param array<string, mixed> $context
     */
    private function isWatching(array $context, string $login, ?string $registered): bool
    {
        $watch = $this->watchDao->get((int) $context['idSite'], $context['type']->getId(), (string) $context['referenceId'], $login);

        return $watch !== null && $watch['watching'] && ($registered === null || $registered <= $watch['created_at']);
    }

    /**
     * Builds and sends one email in the recipient's language.
     *
     * @param array<string, mixed> $context
     */
    private function send(string $emailType, string $login, string $emailAddress, ?string $registered, array $context, ?string $parentAuthor): bool
    {
        $previousLanguage = $this->translator->getCurrentLanguage();

        try {
            $this->translator->setCurrentLanguage($this->languageOf($login));

            $deletedUser = Piwik::translate('Comments_DeletedUser');
            $displayName = static fn (string $name): string => $name === '' ? $deletedUser : $name;

            $email = new CommentNotificationEmail($emailType, $login, $emailAddress, [
                'author' => $displayName((string) $context['author']),
                'recipient' => $login,
                'referenceLabel' => $context['type']->getLabel(),
                // in the recipient's language
                'referenceTitle' => $context['type']->getTitle((int) $context['idSite'], (string) $context['referenceId']),
                'isWatching' => $this->isWatching($context, $login, $registered),
                'siteName' => (string) $context['siteName'],
                'excerpt' => $this->excerpt($context, $displayName),
                'commentUrl' => (string) $context['commentUrl'],
                'unwatchUrl' => (string) $context['unwatchUrl'],
                'parentAuthor' => $parentAuthor === null ? null : $displayName($parentAuthor),
            ]);
            $email->send();

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Comments: could not send the {type} email to {login}: {exception}', [
                'type' => $emailType,
                'login' => $login,
                'exception' => $e,
            ]);

            return false;
        } finally {
            $this->translator->setCurrentLanguage($previousLanguage);
        }
    }

    /**
     * The text of the comment for an email: the first characters, mentions as `@name`, and the number of attached
     * reports. Report names and dates are not included: they would be read with the author's permissions, and the
     * recipient may not be allowed to see them. The link shows the reports with the recipient's own permissions.
     *
     * @param array<string, mixed> $context
     * @param callable(string): string $displayName
     */
    private function excerpt(array $context, callable $displayName): string
    {
        $excerpt = $this->parser->excerpt((string) $context['content'], $displayName, self::EXCERPT_LENGTH);

        $count = count($context['embeds']);
        if ($count === 1) {
            $excerpt .= "\n" . Piwik::translate('Comments_EmailAttachedReport');
        } elseif ($count > 1) {
            $excerpt .= "\n" . Piwik::translate('Comments_EmailAttachedReports', [$count]);
        }

        return $excerpt;
    }

    private function languageOf(string $login): string
    {
        // the model: the API only tells users their own language
        $language = (string) (new LanguagesManagerModel())->getLanguageForUser($login);

        return $language !== '' && LanguagesManagerApi::getInstance()->isLanguageAvailable($language)
            ? $language
            : $this->translator->getDefaultLanguage();
    }

    /**
     * The link to one comment: `comment=<id>` in the hash parameters of a page that uses Matomo's `#?` hash routing,
     * the fragment `#comment-<id>` otherwise.
     */
    public static function commentUrl(string $url, int $idComment): string
    {
        $hashPosition = strpos($url, '#');
        if ($hashPosition !== false && substr($url, $hashPosition + 1, 1) === '?') {
            return $url . '&comment=' . $idComment;
        }
        if ($hashPosition !== false) {
            $url = substr($url, 0, $hashPosition);
        }

        return $url . '#comment-' . $idComment;
    }
}
