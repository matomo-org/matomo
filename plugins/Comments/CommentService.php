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
use Piwik\Piwik;
use Piwik\Plugins\Comments\Content\ContentParser;
use Piwik\Plugins\Comments\Dao\CommentDao;
use Piwik\Plugins\Comments\Dao\ReactionDao;
use Piwik\Plugins\Comments\Dao\WatchDao;
use Piwik\Plugins\Comments\Embeds\EmbedRenderer;
use Piwik\Plugins\Comments\Embeds\EmbedValidator;
use Piwik\Plugins\Comments\Notifications\Notifier;
use Piwik\Site;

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

    public function __construct(
        CommentDao $commentDao,
        ReactionDao $reactionDao,
        WatchDao $watchDao,
        SiteUsers $siteUsers,
        ContentParser $parser,
        EmbedValidator $embedValidator,
        EmbedRenderer $embedRenderer,
        Notifier $notifier
    ) {
        $this->commentDao = $commentDao;
        $this->reactionDao = $reactionDao;
        $this->watchDao = $watchDao;
        $this->siteUsers = $siteUsers;
        $this->parser = $parser;
        $this->embedValidator = $embedValidator;
        $this->embedRenderer = $embedRenderer;
        $this->notifier = $notifier;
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
        $idComments = array_map(static fn ($row) => (int) $row['idcomment'], $rows);
        $reactions = $this->reactionDao->getForComments($idComments);

        $logins = array_merge(array_column($rows, 'login'), array_column($reactions, 'login'));
        foreach ($rows as $row) {
            $logins = array_merge($logins, $this->parser->mentionedLogins((string) $row['content']));
        }
        $existing = $this->siteUsers->existing(array_map('strval', $logins));
        $mentionable = $this->siteUsers->withAccess($idSite);

        $formatter = new CommentFormatter($this->parser, $login, $isSuperUser, $existing, $mentionable, Site::getTimezoneFor($idSite));
        $reactionsByComment = [];
        foreach ($reactions as $reaction) {
            $reactionsByComment[(int) $reaction['idcomment']][] = $reaction;
        }

        $repliesByParent = [];
        foreach ($replies as $reply) {
            $repliesByParent[(int) $reply['parent_id']][] = $formatter->format($reply, $reactionsByComment[(int) $reply['idcomment']] ?? []);
        }

        $comments = [];
        foreach ($page as $row) {
            $comment = $formatter->format($row, $reactionsByComment[(int) $row['idcomment']] ?? []);
            $comment['replies'] = $repliesByParent[(int) $row['idcomment']] ?? [];
            $comments[] = $comment;
        }

        $last = end($page);

        return [
            'total' => $this->commentDao->countVisible($idSite, $referenceType, $referenceId),
            'watching' => $this->watchDao->get($idSite, $referenceType, $referenceId, $login) === true,
            'sort' => $sort,
            'comments' => $comments,
            'hasMore' => $hasMore,
            'nextCursor' => $hasMore && $last ? (int) $last['idcomment'] : null,
        ];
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

        $parent = null;
        $parentId = null;
        if ($idParent > 0) {
            $target = $this->commentDao->get($idSite, $idParent);
            if ($target === null || $target['reference_type'] !== $referenceType || (string) $target['reference_id'] !== $referenceId) {
                throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorCommentNotFound'));
            }
            if (!empty($target['deleted_at'])) {
                throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorCommentDeleted'));
            }
            $parent = $target;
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
        $idComment = $this->commentDao->add($idSite, $referenceType, $referenceId, $parentId, $login, $content, empty($embeds) ? null : (string) json_encode($embeds));
        $comment = $this->commentDao->get($idSite, $idComment);
        if ($comment === null) {
            throw new \RuntimeException('The comment was not saved.');
        }

        $mentioned = $this->mentionedWithAccess($idSite, $content);
        $this->watchDao->watchAutomatically($idSite, $referenceType, $referenceId, array_merge([$login], $mentioned));

        /**
         * Triggered after a comment or a reply was added, before the emails are sent.
         *
         * @param array $comment The stored comment: `idcomment`, `idsite`, `reference_type`, `reference_id`,
         *                       `parent_id` (null for a top-level comment), `login`, `content` (mentions as
         *                       `@[login]` tokens), `embeds` (JSON or null) and `created_at`.
         */
        Piwik::postEvent('Comments.commentAdded', [$comment]);

        $this->notifier->notify($idSite, $type, $referenceId, $comment, $mentioned, true, $parent === null ? null : (string) $parent['login']);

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
        $idComment = (int) $comment['idcomment'];

        $before = $this->parser->mentionedLogins((string) $comment['content']);
        $this->commentDao->updateContent($idSite, $idComment, $content);
        $updated = $this->commentDao->get($idSite, $idComment);
        if ($updated === null || !empty($updated['deleted_at'])) {
            // deleted by someone else since it was loaded: no event, no email
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorCommentDeleted'));
        }

        /**
         * Triggered after a comment's text was changed.
         *
         * @param array $comment The stored comment after the change, see `Comments.commentAdded`.
         * @param array $previous The stored comment before the change.
         */
        Piwik::postEvent('Comments.commentUpdated', [$updated, $comment]);

        $newMentions = array_values(array_diff($this->mentionedWithAccess($idSite, $content), $before));
        if (!empty($newMentions)) {
            $this->watchDao->watchAutomatically($idSite, $type->getId(), (string) $comment['reference_id'], $newMentions);
            $this->notifier->notify($idSite, $type, (string) $comment['reference_id'], $updated, $newMentions, false);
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
         * deleted top-level comment keeps its replies.
         *
         * @param array $comment The stored comment before it was deleted, see `Comments.commentAdded`.
         */
        Piwik::postEvent('Comments.commentDeleted', [$comment]);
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
        $reactions = $this->reactionDao->getForComments([(int) $comment['idcomment']]);
        $logins = array_merge([(string) $comment['login']], array_column($reactions, 'login'), $this->parser->mentionedLogins((string) $comment['content']));
        $formatter = new CommentFormatter($this->parser, $login, $isSuperUser, $this->siteUsers->existing(array_map('strval', $logins)), $this->siteUsers->withAccess($idSite), Site::getTimezoneFor($idSite));

        $formatted = $formatter->format($comment, $reactions);
        $formatted['replies'] = [];

        return $formatted;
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
