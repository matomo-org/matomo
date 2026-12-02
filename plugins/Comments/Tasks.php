<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments;

use Piwik\Plugins\Comments\Dao\CommentDao;
use Piwik\Plugins\Comments\Dao\ReactionDao;
use Piwik\Plugins\Comments\Dao\WatchDao;
use Psr\Log\LoggerInterface;

class Tasks extends \Piwik\Plugin\Tasks
{
    private CommentService $comments;

    private ReferenceTypes $referenceTypes;

    private LoggerInterface $logger;

    public function __construct(CommentService $comments, ReferenceTypes $referenceTypes, LoggerInterface $logger)
    {
        $this->comments = $comments;
        $this->referenceTypes = $referenceTypes;
        $this->logger = $logger;
    }

    public function schedule()
    {
        $this->daily('cleanUpDeletedSitesAndUsers', null, self::LOWEST_PRIORITY);
        $this->daily('deleteConversationsOfDeletedObjects', null, self::LOWEST_PRIORITY);
    }

    /**
     * Applies the website and user deletions the event handlers missed: the plugin was deactivated, MySQL restarted,
     * the request died in the middle, or UsersManager swallowed an exception of a handler. In batches; idempotent and
     * without stored state, so a run that stops half-way is completed by the next one.
     */
    public function cleanUpDeletedSitesAndUsers(): void
    {
        $comments = (new CommentDao())->cleanUpDeletedSitesAndUsers();
        // comments first: the reactions of their comments go with them
        $reactions = (new ReactionDao())->cleanUpDeletedSitesAndUsers();
        $watches = (new WatchDao())->cleanUpDeletedSitesAndUsers();

        if ($comments + $reactions + $watches > 0) {
            $this->logger->info('Comments: cleaned up {comments} comments, {reactions} reactions and {watches} watches of deleted websites and users', [
                'comments' => $comments,
                'reactions' => $reactions,
                'watches' => $watches,
            ]);
        }
    }

    /**
     * Deletes the conversations about objects that no longer exist (a safety net for objects deleted without the
     * `Comments.deleteReferences` event), asking each reference type registered now. A type whose plugin is
     * deactivated is not registered and never swept: its objects may still exist.
     */
    public function deleteConversationsOfDeletedObjects(): void
    {
        $deleted = $this->comments->deleteReferencesOfDeletedObjects(array_values($this->referenceTypes->all()));

        if ($deleted > 0) {
            $this->logger->info('Comments: deleted {count} comments about objects that no longer exist', ['count' => $deleted]);
        }
    }
}
