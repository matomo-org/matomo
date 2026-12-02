<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\Notifications;

use Piwik\Option;
use Piwik\Plugins\Comments\Content\ContentParser;
use Piwik\Plugins\Comments\Dao\CommentDao;
use Piwik\Plugins\Comments\Dao\WatchDao;
use Piwik\Plugins\Comments\ReferenceType;
use Piwik\Plugins\Comments\ReferenceTypes;
use Piwik\Plugins\Comments\SiteUsers;
use Psr\Log\LoggerInterface;

/**
 * The hourly email to the users watching a conversation: one email per conversation and watcher with the comments
 * added since the last run (the single-comment email when there is only one).
 *
 * There is no queue: the option {@see CURSOR_OPTION} holds the id of the last comment processed. A run takes the
 * newest comment id as a snapshot, moves the cursor to it before sending anything, and then sends the comments in
 * between. A run that dies half-way never sends an email twice; its remaining digests are skipped (accepted). On the
 * first run (no cursor) the cursor is set to the newest comment and nothing is sent.
 *
 * Left out for a recipient: their own comments, comments that mention them (they got the mention email), deleted
 * comments (also those deleted since they were posted), and conversations they can no longer see.
 */
class DigestSender
{
    public const CURSOR_OPTION = 'Comments.watcherDigestCursor';

    private CommentDao $commentDao;

    private WatchDao $watchDao;

    private SiteUsers $siteUsers;

    private ReferenceTypes $referenceTypes;

    private ContentParser $parser;

    private Notifier $notifier;

    private LoggerInterface $logger;

    public function __construct(
        CommentDao $commentDao,
        WatchDao $watchDao,
        SiteUsers $siteUsers,
        ReferenceTypes $referenceTypes,
        ContentParser $parser,
        Notifier $notifier,
        LoggerInterface $logger
    ) {
        $this->commentDao = $commentDao;
        $this->watchDao = $watchDao;
        $this->siteUsers = $siteUsers;
        $this->referenceTypes = $referenceTypes;
        $this->parser = $parser;
        $this->notifier = $notifier;
        $this->logger = $logger;
    }

    /**
     * @return array{digests: int, single: int} how many emails of each kind were sent
     */
    public function run(): array
    {
        $sent = ['digests' => 0, 'single' => 0];
        $upToId = $this->commentDao->getMaxId();
        $cursor = Option::get(self::CURSOR_OPTION);
        if ($cursor === false || !is_numeric($cursor)) {
            // first run: from now on
            Option::set(self::CURSOR_OPTION, (string) $upToId);

            return $sent;
        }
        $afterId = (int) $cursor;
        if ($upToId <= $afterId) {
            return $sent;
        }
        // moved before sending: a run that dies never sends an email twice (it may skip some)
        Option::set(self::CURSOR_OPTION, (string) $upToId);

        $conversations = [];
        foreach ($this->commentDao->getNotDeletedInIdRange($afterId, $upToId) as $comment) {
            $key = $comment['idsite'] . "\n" . $comment['reference_type'] . "\n" . $comment['reference_id'];
            $conversations[$key][] = $comment;
        }
        if (empty($conversations)) {
            return $sent;
        }

        $parentIds = [];
        foreach ($conversations as $comments) {
            foreach ($comments as $comment) {
                if (!empty($comment['parent_id'])) {
                    $parentIds[] = (int) $comment['parent_id'];
                }
            }
        }
        $parentAuthors = $this->commentDao->getLogins($parentIds);
        $types = $this->referenceTypes->all();
        // access as it is now
        $this->siteUsers->reset();

        $this->notifier->inOneConnection(function () use ($conversations, $parentAuthors, $types, &$sent): void {
            foreach ($conversations as $comments) {
                $first = $comments[0];
                $type = $types[(string) $first['reference_type']] ?? null;
                if ($type === null) {
                    // its plugin is deactivated: nothing can be shown
                    continue;
                }
                try {
                    $this->sendConversation($type, (int) $first['idsite'], (string) $first['reference_id'], $comments, $parentAuthors, $sent);
                } catch (\Throwable $e) {
                    $this->logger->error('Comments: could not send the digest of a conversation: {exception}', ['exception' => $e]);
                }
            }
        });

        return $sent;
    }

    /**
     * @param array<int, array<string, mixed>> $comments the new comments of the conversation, oldest first
     * @param array<int, string> $parentAuthors
     * @param array{digests: int, single: int} $sent
     */
    private function sendConversation(ReferenceType $type, int $idSite, string $referenceId, array $comments, array $parentAuthors, array &$sent): void
    {
        $users = $this->siteUsers->withAccess($idSite);
        $canReceive = $this->notifier->canReceive($users, $idSite, $type, $referenceId);

        $mentions = [];
        foreach ($comments as $comment) {
            $mentions[(int) $comment['idcomment']] = $this->parser->mentionedLogins((string) $comment['content']);
        }

        foreach ($this->watchDao->getWatchers($idSite, $type->getId(), $referenceId) as $login => $watchedSince) {
            $login = (string) $login;
            // a watch stored before the account registered belongs to a deleted account with the same login
            if (!isset($users[$login]) || ($users[$login]['registered'] !== null && $users[$login]['registered'] > $watchedSince)) {
                continue;
            }
            if (!$canReceive($login)) {
                continue;
            }

            $items = [];
            foreach ($comments as $comment) {
                if ((string) $comment['login'] === $login || in_array($login, $mentions[(int) $comment['idcomment']], true)) {
                    continue;
                }
                $items[] = [
                    'comment' => $comment,
                    'parentAuthor' => empty($comment['parent_id']) ? null : ($parentAuthors[(int) $comment['parent_id']] ?? ''),
                ];
            }
            if (empty($items)) {
                continue;
            }

            $recipient = ['login' => $login, 'email' => $users[$login]['email'], 'registered' => $users[$login]['registered']];
            if (count($items) === 1) {
                if ($this->notifier->sendCommentEmail($recipient, $idSite, $type, $referenceId, $items[0]['comment'], $items[0]['parentAuthor'])) {
                    $sent['single']++;
                }
            } elseif ($this->notifier->sendDigestEmail($recipient, $idSite, $type, $referenceId, $items)) {
                $sent['digests']++;
            }
        }
    }
}
