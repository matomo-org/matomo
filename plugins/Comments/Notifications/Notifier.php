<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\Notifications;

use Piwik\Plugins\Comments\Content\ContentParser;
use Piwik\Plugins\Comments\Dao\WatchDao;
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
 * Sends the emails about a new or edited comment, synchronously, right after it was saved.
 *
 * Nothing here may make saving the comment fail: every error is logged and swallowed.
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

    public function __construct(
        WatchDao $watchDao,
        SiteUsers $siteUsers,
        ContentParser $parser,
        RecipientCalculator $calculator,
        Translator $translator,
        LoggerInterface $logger
    ) {
        $this->watchDao = $watchDao;
        $this->siteUsers = $siteUsers;
        $this->parser = $parser;
        $this->calculator = $calculator;
        $this->translator = $translator;
        $this->logger = $logger;
    }

    /**
     * @param array<string, mixed> $comment the stored comment
     * @param string[] $mentioned the users the comment mentions (for an edit: only the new ones)
     * @param string|null $parentAuthor for a reply, the author of the comment it replies to ('' for a deleted user)
     * @return array{mention: string[], comment: string[]} who was sent which email (tests, logs)
     */
    public function notify(int $idSite, ReferenceType $type, string $referenceId, array $comment, array $mentioned, bool $isNewComment, ?string $parentAuthor = null): array
    {
        $sent = ['mention' => [], 'comment' => []];

        try {
            // Read access once more right before sending: it may have changed since the mentions were resolved. The
            // access table is Matomo's record of other users' access (see SiteUsers::withAccess()); the
            // Access.modifyUserAccess event only adjusts the current request's user.
            $this->siteUsers->reset();
            $users = $this->siteUsers->withAccess($idSite);
            $canReceive = function (string $login) use ($users, $idSite, $type, $referenceId): bool {
                return isset($users[$login]) && $users[$login]['email'] !== ''
                    && $type->isVisibleToUser($idSite, $referenceId, $login);
            };

            $watchers = [];
            if ($isNewComment) {
                foreach ($this->watchDao->getWatchers($idSite, $type->getId(), $referenceId) as $watcher => $watchedSince) {
                    // a watch left by a deleted account with the same login sends nothing
                    if (isset($users[$watcher]) && ($users[$watcher]['registered'] === null || $users[$watcher]['registered'] <= $watchedSince)) {
                        $watchers[] = (string) $watcher;
                    }
                }
            }
            $recipients = $this->calculator->compute((string) $comment['login'], $mentioned, $watchers, $canReceive, $isNewComment);
            if (empty($recipients['mention']) && empty($recipients['comment'])) {
                return $sent;
            }

            $context = $this->context($idSite, $type, $referenceId, $comment);
            foreach ([CommentNotificationEmail::TYPE_MENTION => $recipients['mention'], CommentNotificationEmail::TYPE_COMMENT => $recipients['comment']] as $emailType => $logins) {
                foreach ($logins as $login) {
                    if ($this->send($emailType, $login, $users[$login]['email'], $users[$login]['registered'], $context, $parentAuthor)) {
                        $sent[$emailType][] = $login;
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Comments: could not send the emails about comment {idComment}: {exception}', [
                'idComment' => $comment['idcomment'] ?? '',
                'exception' => $e,
            ]);
        }

        return $sent;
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
