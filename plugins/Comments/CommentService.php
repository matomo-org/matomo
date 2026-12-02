<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments;

use Piwik\Date;
use Piwik\Db;
use Piwik\Piwik;
use Piwik\Plugins\Comments\Content\ContentParser;
use Piwik\Plugins\Comments\Dao\CommentDao;
use Piwik\Plugins\Comments\Dao\ReactionDao;
use Piwik\Plugins\Comments\Dao\WatchDao;
use Piwik\Plugins\Comments\Embeds\EmbedRenderer;
use Piwik\Plugins\Comments\Embeds\EmbedValidator;
use Piwik\Plugins\Comments\Notifications\Notifier;
use Piwik\Site;
use Psr\Log\LoggerInterface;

/**
 * What the API does once permissions are checked: reading a thread, writing comments, reactions and watching.
 *
 * Reading a page of a thread takes a fixed number of queries whatever the number of comments, replies, reactions and
 * users.
 */
class CommentService
{
    /**
     * The most characters a comment may have (as typed, an emoji counts once).
     */
    public const MAX_LENGTH = 5000;

    /**
     * Top-level comments per page; their replies come with them.
     */
    public const PAGE_SIZE = 50;

    /**
     * The most replies a top-level comment may have, which also bounds the replies read for a page.
     */
    public const MAX_REPLIES = 100;

    /**
     * The most users one comment may mention (distinct users, in the whole comment, also after an edit).
     */
    public const MAX_MENTIONS = 20;

    public const MAX_MENTION_SUGGESTIONS = 10;

    public const SORT_OLDEST = 'oldest';
    public const SORT_NEWEST = 'newest';

    private CommentDao $commentDao;

    private ReactionDao $reactionDao;

    private WatchDao $watchDao;

    private SiteUsers $siteUsers;

    private ContentParser $parser;

    private EmbedValidator $embedValidator;

    private EmbedRenderer $embedRenderer;

    private Notifier $notifier;

    private LoggerInterface $logger;

    private RateLimit $rateLimit;

    public function __construct(
        CommentDao $commentDao,
        ReactionDao $reactionDao,
        WatchDao $watchDao,
        SiteUsers $siteUsers,
        ContentParser $parser,
        EmbedValidator $embedValidator,
        EmbedRenderer $embedRenderer,
        Notifier $notifier,
        LoggerInterface $logger,
        RateLimit $rateLimit
    ) {
        $this->commentDao = $commentDao;
        $this->reactionDao = $reactionDao;
        $this->watchDao = $watchDao;
        $this->siteUsers = $siteUsers;
        $this->parser = $parser;
        $this->embedValidator = $embedValidator;
        $this->embedRenderer = $embedRenderer;
        $this->notifier = $notifier;
        $this->logger = $logger;
        $this->rateLimit = $rateLimit;
    }

    /**
     * One page of a thread: top-level comments in the requested order, each with its replies (oldest first).
     *
     * @return array<string, mixed>
     */
    public function getThread(int $idSite, ReferenceType $type, string $referenceId, string $sort, int $after, string $login, bool $isSuperUser): array
    {
        $referenceType = $type->getId();
        $page = $this->commentDao->getTopLevelPage($idSite, $referenceType, $referenceId, $sort === self::SORT_NEWEST ? 'desc' : 'asc', $after, self::PAGE_SIZE + 1);
        $hasMore = count($page) > self::PAGE_SIZE;
        $page = array_slice($page, 0, self::PAGE_SIZE);

        $replies = $this->commentDao->getReplies($idSite, $referenceType, $referenceId, array_map(static fn ($row) => (int) $row['idcomment'], $page));
        $rows = array_merge($page, $replies);
        $reactions = $this->reactionDao->getSummaries(array_map(static fn ($row) => (int) $row['idcomment'], $rows), $login);

        // the logins whose accounts are looked up, each once (authors, the reactors shown, the current user)
        $logins = [$login => true];
        foreach ($rows as $row) {
            $logins[(string) $row['login']] = true;
        }
        foreach ($reactions as $byEmoji) {
            foreach ($byEmoji as $summary) {
                foreach ($summary['users'] as $reactor) {
                    $logins[$reactor] = true;
                }
            }
        }
        $registrations = $this->siteUsers->registrations($logins, true);

        $formatter = new CommentFormatter($this->parser, $login, $isSuperUser, $registrations, $this->siteUsers->withAccess($idSite), Site::getTimezoneFor($idSite));

        $repliesByParent = [];
        foreach ($replies as $reply) {
            $repliesByParent[(int) $reply['parent_id']][] = $formatter->format($reply, $reactions[(int) $reply['idcomment']] ?? []);
        }

        $comments = [];
        foreach ($page as $row) {
            $comment = $formatter->format($row, $reactions[(int) $row['idcomment']] ?? []);
            $comment['replies'] = $repliesByParent[(int) $row['idcomment']] ?? [];
            $comments[] = $comment;
        }

        $last = end($page);

        return [
            'total' => $this->commentDao->countVisible($idSite, $referenceType, $referenceId),
            'watching' => $this->isWatching($idSite, $referenceType, $referenceId, $login, $registrations),
            'sort' => $sort,
            'comments' => $comments,
            'hasMore' => $hasMore,
            'nextCursor' => $hasMore && $last ? (int) $last['idcomment'] : null,
        ];
    }

    /**
     * Where a comment of the conversation is listed, so a link to it can load its page directly: its top-level
     * comment and the cursor (`after` of getComments) of the page that lists it. Null when the comment isn't listed
     * (unknown, of another conversation, or deleted without replies).
     *
     * @return array{idComment: int, topLevelId: int, after: int}|null
     */
    public function locate(int $idSite, ReferenceType $type, string $referenceId, int $idComment, string $sort): ?array
    {
        $comment = $this->commentDao->get($idSite, $idComment);
        if ($comment === null || $comment['reference_type'] !== $type->getId() || (string) $comment['reference_id'] !== $referenceId) {
            return null;
        }
        if (!empty($comment['parent_id']) && !empty($comment['deleted_at'])) {
            return null;
        }
        $topLevelId = empty($comment['parent_id']) ? $idComment : (int) $comment['parent_id'];
        $order = $sort === self::SORT_NEWEST ? 'desc' : 'asc';

        $top = $topLevelId === $idComment ? $comment : $this->commentDao->get($idSite, $topLevelId);
        if ($top === null || (!empty($top['deleted_at']) && $this->commentDao->countReplies($idSite, $topLevelId) === 0)) {
            return null;
        }

        $position = $this->commentDao->countTopLevelBefore($idSite, $type->getId(), $referenceId, $topLevelId, $order);
        $pageStart = intdiv($position, self::PAGE_SIZE) * self::PAGE_SIZE;
        $after = $pageStart === 0 ? 0 : $this->commentDao->getTopLevelIdAt($idSite, $type->getId(), $referenceId, $pageStart - 1, $order);

        return ['idComment' => $idComment, 'topLevelId' => $topLevelId, 'after' => $after];
    }

    /**
     * Adds a comment or a reply, watches the conversation for the author and the mentioned users, and sends the
     * emails. A reply to a reply is added to the same top-level comment.
     *
     * @param mixed $embeds
     * @return array<string, mixed> the new comment, formatted as in a thread
     */
    public function add(int $idSite, ReferenceType $type, string $referenceId, string $text, int $idParent, $embeds, string $login, bool $isSuperUser): array
    {
        $text = $this->checkText($text);
        $referenceType = $type->getId();

        $parentId = null;
        if ($idParent > 0) {
            $target = $this->commentDao->get($idSite, $idParent);
            if ($target === null || $target['reference_type'] !== $referenceType || (string) $target['reference_id'] !== $referenceId) {
                throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorCommentNotFound'));
            }
            if (!empty($target['deleted_at'])) {
                throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorCommentDeleted'));
            }
            $parentId = (int) $target['idcomment'];
            if (!empty($target['parent_id'])) {
                // one level of replies: the reply goes under the same top-level comment
                $parentId = (int) $target['parent_id'];
            }
            if ($this->commentDao->countReplies($idSite, $parentId) >= self::MAX_REPLIES) {
                throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorTooManyReplies', [self::MAX_REPLIES]));
            }
        }

        $embeds = $this->embedValidator->normalise($idSite, $embeds);
        $content = $this->encode($idSite, $text);
        $this->checkMentionCount($content);
        $mentioned = $this->mentionedWithAccess($idSite, $content);
        $users = $this->siteUsers->withAccess($idSite);
        $watchers = [$login => $users[$login]['registered'] ?? null];
        foreach ($mentioned as $mention) {
            $watchers[$mention] = $users[$mention]['registered'] ?? null;
        }

        // counted before saving, without a lock: see RateLimit
        $this->rateLimit->check($login);

        // the comment and the watches it implies are saved together, or not at all
        /** @var \Zend_Db_Adapter_Abstract $db (Matomo's database adapters extend it) */
        $db = Db::get();
        $db->beginTransaction();
        try {
            $idComment = $this->commentDao->add($idSite, $referenceType, $referenceId, $parentId, $login, $content, empty($embeds) ? null : (string) json_encode($embeds));
            $this->watchDao->watchAutomatically($idSite, $referenceType, $referenceId, $watchers);
            $comment = $this->commentDao->get($idSite, $idComment);
            if ($comment === null) {
                throw new \RuntimeException('The comment was not saved.');
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        // saved: from here on nothing may make the request fail (it would be retried and the comment posted twice)
        /**
         * Triggered after a comment or a reply was added, before the emails are sent. An exception thrown by a
         * listener is logged and doesn't fail the request.
         *
         * @param array $comment The stored comment: `idcomment`, `idsite`, `reference_type`, `reference_id`,
         *                       `parent_id` (null for a top-level comment), `login`, `content` (mentions as
         *                       `@[login]` tokens), `embeds` (JSON or null) and `created_at`.
         */
        $this->postEventSafely('Comments.commentAdded', [$comment]);

        // after the response; watchers get it in the hourly digest
        $this->notifier->notifyMentions($idSite, $type, $referenceId, $comment, $mentioned);

        return $this->formatOne($idSite, $comment, $login, $isSuperUser);
    }

    /**
     * Changes the text of the author's own comment; only the users it newly mentions get an email.
     *
     * @param array<string, mixed> $comment the stored comment, already checked to belong to the user
     * @return array<string, mixed> the comment, formatted as in a thread
     */
    public function update(int $idSite, ReferenceType $type, array $comment, string $text, string $login, bool $isSuperUser): array
    {
        $text = $this->checkText($text);
        $content = $this->encode($idSite, $text);
        $this->checkMentionCount($content);
        $idComment = (int) $comment['idcomment'];
        $referenceId = (string) $comment['reference_id'];
        $users = $this->siteUsers->withAccess($idSite);

        /** @var \Zend_Db_Adapter_Abstract $db (Matomo's database adapters extend it) */
        $db = Db::get();
        $db->beginTransaction();
        try {
            // the text as saved now (an edit made meanwhile in another tab counts): the last write wins, and only the
            // mentions this edit adds to it are notified
            $current = $this->commentDao->getForUpdate($idSite, $idComment);
            if ($current === null || !empty($current['deleted_at'])) {
                // deleted by someone else since it was loaded: no change, no event, no email
                throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorCommentDeleted'));
            }
            $newMentions = array_values(array_diff($this->mentionedWithAccess($idSite, $content), $this->parser->mentionedLogins((string) $current['content'])));

            $this->commentDao->updateContent($idSite, $idComment, $content);
            if (!empty($newMentions)) {
                $watchers = [];
                foreach ($newMentions as $mention) {
                    $watchers[$mention] = $users[$mention]['registered'] ?? null;
                }
                $this->watchDao->watchAutomatically($idSite, $type->getId(), $referenceId, $watchers);
            }
            $updated = $this->commentDao->get($idSite, $idComment);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        /**
         * Triggered after a comment's text was changed. An exception thrown by a listener is logged and doesn't fail
         * the request.
         *
         * @param array $comment The stored comment after the change, see `Comments.commentAdded`.
         * @param array $previous The stored comment before the change.
         */
        $this->postEventSafely('Comments.commentUpdated', [$updated, $current]);

        if (!empty($newMentions)) {
            $this->notifier->notifyMentions($idSite, $type, $referenceId, $updated, $newMentions);
        }

        return $this->formatOne($idSite, $updated, $login, $isSuperUser);
    }

    /**
     * Soft-deletes a comment. Its reactions go; its replies stay.
     *
     * @param array<string, mixed> $comment the stored comment, already checked
     */
    public function delete(int $idSite, array $comment): void
    {
        $idComment = (int) $comment['idcomment'];
        $this->commentDao->markDeleted($idSite, $idComment);
        $this->reactionDao->deleteForComment($idComment);

        /**
         * Triggered after a comment was deleted. The comment stays in the database, marked as deleted, so that a
         * deleted top-level comment keeps its replies. An exception thrown by a listener is logged and doesn't fail the
         * request.
         *
         * @param array $comment The stored comment before it was deleted, see `Comments.commentAdded`.
         */
        $this->postEventSafely('Comments.commentDeleted', [$comment]);
    }

    /**
     * @param array<string, mixed> $comment the stored comment, already checked not to be deleted
     * @return array<int, array<string, mixed>> the comment's reactions after the change
     */
    public function toggleReaction(int $idSite, array $comment, string $emoji, string $login, bool $isSuperUser): array
    {
        if (!$this->reactionDao->toggle((int) $comment['idcomment'], $login, $emoji)) {
            // removed, or not added because the comment was deleted since it was loaded
            $current = $this->commentDao->get($idSite, (int) $comment['idcomment']);
            if ($current === null || !empty($current['deleted_at'])) {
                throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorCommentDeleted'));
            }
        }

        return $this->formatOne($idSite, $comment, $login, $isSuperUser)['reactions'];
    }

    public function setWatching(int $idSite, ReferenceType $type, string $referenceId, string $login, bool $watching): void
    {
        $this->watchDao->set($idSite, $type->getId(), $referenceId, $login, $watching);
    }

    /**
     * Users who can be mentioned in the website's conversations, matching what was typed after `@`: logins starting
     * with it first. Super users are included (they have access to every website), and so is the current user, as
     * in other tools (mentioning yourself sends no email). Never an email address.
     *
     * @return list<array{login: string, name: string}>
     */
    public function getMentionableUsers(int $idSite, string $query): array
    {
        $query = mb_strtolower(trim($query), 'UTF-8');
        $starting = [];
        $containing = [];
        foreach ($this->siteUsers->withAccess($idSite) as $user) {
            // (array keys of numeric logins are integers: use the login of the row)
            $login = $user['login'];
            $position = $query === '' ? 0 : mb_strpos(mb_strtolower($login, 'UTF-8'), $query, 0, 'UTF-8');
            if ($position === 0) {
                $starting[] = ['login' => $login, 'name' => $login];
            } elseif ($position !== false) {
                $containing[] = ['login' => $login, 'name' => $login];
            }
        }

        return array_slice(array_merge($starting, $containing), 0, self::MAX_MENTION_SUGGESTIONS);
    }

    /**
     * The live data of one embed of a comment, read with the current user's permissions.
     *
     * @param array<string, mixed> $comment the stored comment, already checked
     * @return array<string, mixed>
     */
    public function getEmbed(int $idSite, array $comment, int $index): array
    {
        $embeds = json_decode((string) ($comment['embeds'] ?? ''), true);
        if (!empty($comment['deleted_at']) || !is_array($embeds) || !isset($embeds[$index]) || !is_array($embeds[$index])) {
            return ['available' => false];
        }

        return $this->embedRenderer->render($idSite, $embeds[$index]);
    }

    /**
     * @param array<string, mixed> $comment
     * @return array<string, mixed>
     */
    private function formatOne(int $idSite, array $comment, string $login, bool $isSuperUser): array
    {
        $idComment = (int) $comment['idcomment'];
        $reactions = $this->reactionDao->getSummaries([$idComment], $login);
        $logins = [$login => true, (string) $comment['login'] => true];
        foreach ($reactions[$idComment] ?? [] as $summary) {
            foreach ($summary['users'] as $reactor) {
                $logins[$reactor] = true;
            }
        }
        $formatter = new CommentFormatter($this->parser, $login, $isSuperUser, $this->siteUsers->registrations($logins, true), $this->siteUsers->withAccess($idSite), Site::getTimezoneFor($idSite));

        $formatted = $formatter->format($comment, $reactions[$idComment] ?? []);
        $formatted['replies'] = [];

        return $formatted;
    }

    /**
     * Deletes the conversations about objects that were deleted: comments, reactions and watches, in batches, without
     * emails. See the `Comments.deleteReferences` event.
     *
     * @param array<int|string> $referenceIds
     * @return int the number of comments deleted
     */
    public function deleteReferences(int $idSite, string $referenceType, array $referenceIds): int
    {
        $referenceIds = array_values(array_unique(array_filter(array_map('strval', $referenceIds), static fn ($id) => $id !== '')));
        $deleted = 0;
        foreach (array_chunk($referenceIds, CommentDao::BATCH_SIZE) as $batch) {
            while ($ids = $this->commentDao->getIdsOfReferences($idSite, $referenceType, $batch)) {
                // reactions first: they are found through their comments
                $this->reactionDao->deleteForComments($ids);
                $deleted += $this->commentDao->deleteByIds($ids);
            }
            $this->watchDao->deleteForReferences($idSite, $referenceType, $batch);
        }

        return $deleted;
    }

    /**
     * Deletes the conversations about objects that no longer exist, for the reference types registered now (a type
     * whose plugin is deactivated is never swept: its objects may still exist). Asks each type in batches through
     * {@see ReferenceType::getExistingReferenceIds()}.
     *
     * @param ReferenceType[] $types
     * @return int the number of comments deleted
     */
    public function deleteReferencesOfDeletedObjects(array $types): int
    {
        $deleted = 0;
        foreach ($types as $type) {
            $afterIdSite = 0;
            $afterReferenceId = '';
            while ($references = $this->commentDao->getReferencesAfter($type->getId(), $afterIdSite, $afterReferenceId)) {
                $bySite = [];
                foreach ($references as $reference) {
                    $bySite[$reference['idsite']][] = $reference['reference_id'];
                }
                foreach ($bySite as $idSite => $referenceIds) {
                    $existing = array_map('strval', $type->getExistingReferenceIds((int) $idSite, $referenceIds));
                    $gone = array_values(array_diff($referenceIds, $existing));
                    if (!empty($gone)) {
                        $deleted += $this->deleteReferences((int) $idSite, $type->getId(), $gone);
                    }
                }
                $last = end($references);
                $afterIdSite = $last['idsite'];
                $afterReferenceId = $last['reference_id'];
                if (count($references) < CommentDao::BATCH_SIZE) {
                    break;
                }
            }
        }

        return $deleted;
    }

    /**
     * Whether the user watches the conversation: a watch stored before the user registered belongs to a deleted
     * account with the same login.
     *
     * @param array<string, ?string> $registrations
     */
    private function isWatching(int $idSite, string $referenceType, string $referenceId, string $login, array $registrations): bool
    {
        $watch = $this->watchDao->get($idSite, $referenceType, $referenceId, $login);

        return $watch !== null && $watch['watching'] && SiteUsers::isSameAccount($registrations, $login, $watch['created_at']);
    }

    /**
     * Posts an event after a change was saved: a failing listener is logged, the request still succeeds.
     *
     * @param array<int, mixed> $parameters
     */
    private function postEventSafely(string $event, array $parameters): void
    {
        try {
            Piwik::postEvent($event, $parameters);
        } catch (\Throwable $e) {
            $this->logger->error('Comments: a listener of {event} failed: {exception}', ['event' => $event, 'exception' => $e]);
        }
    }

    private function checkText(string $text): string
    {
        $text = $this->parser->normalise($text);
        if ($text === '') {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorEmptyComment'));
        }
        if ($this->parser->length($text) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorCommentTooLong', [self::MAX_LENGTH]));
        }

        return $text;
    }

    /**
     * @throws \InvalidArgumentException when the comment mentions more than MAX_MENTIONS users
     */
    private function checkMentionCount(string $content): void
    {
        if (count(array_unique($this->parser->mentionedLogins($content))) > self::MAX_MENTIONS) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorTooManyMentions', [self::MAX_MENTIONS]));
        }
    }

    private function encode(int $idSite, string $text): string
    {
        return $this->parser->encode($text, function (string $typed) use ($idSite): ?string {
            return $this->siteUsers->resolveMention($idSite, $typed);
        });
    }

    /**
     * @return string[] the mentioned users who currently have access to the website
     */
    private function mentionedWithAccess(int $idSite, string $content): array
    {
        return array_values(array_filter($this->parser->mentionedLogins($content), function (string $login) use ($idSite): bool {
            return $this->siteUsers->hasAccess($idSite, $login);
        }));
    }

    /**
     * Matomo stores UTC datetimes; the browser shows them in the user's timezone.
     */
    public static function toIso(?string $datetime): ?string
    {
        if ($datetime === null || $datetime === '') {
            return null;
        }

        return Date::factory($datetime)->toString('Y-m-d\TH:i:s\Z');
    }
}
