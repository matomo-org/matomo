<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments;

/**
 * A kind of object people can comment on, such as an insight, a goal or a dashboard. The plugin that owns the object
 * registers it with the `Comments.addReferenceTypes` event; the Comments plugin then stores the conversation, checks
 * permissions, sends the emails and renders the thread.
 *
 * A conversation is identified by the website, the reference type's {@see getId()} and a reference id (for example
 * the id of the goal). Before any comment is read or written, {@see checkAccess()} must confirm that the object
 * exists, belongs to the website and may be seen by the current user. The Comments plugin always checks that the user
 * is logged in and has at least view access to the website first.
 *
 * **Example**
 *
 *     public function registerEvents()
 *     {
 *         return ['Comments.addReferenceTypes' => 'addCommentReferenceTypes'];
 *     }
 *
 *     public function addCommentReferenceTypes(array &$referenceTypes): void
 *     {
 *         $referenceTypes[] = new GoalReferenceType();
 *     }
 *
 * The thread is shown by mounting the `CommentThread` Vue component of the Comments plugin.
 *
 * @api
 * @since 6.1.0
 */
abstract class ReferenceType
{
    /**
     * A short unique id made of letters, digits and underscores, at most 50 characters, for example `goal`. It is
     * stored with every comment, so it must never change.
     */
    abstract public function getId(): string;

    /**
     * The translated name of the kind of object, in lower case as it appears in a sentence, for example "goal".
     */
    abstract public function getLabel(): string;

    /**
     * Throws an exception unless the object exists, belongs to the website and may be seen by the current user. View
     * access to the website has already been checked.
     *
     * @param string $referenceId Already checked to be a non-empty string of at most 100 letters, digits, `_`, `-`,
     *                            `.` and `:`.
     * @throws \Exception
     */
    abstract public function checkAccess(int $idSite, string $referenceId): void;

    /**
     * The title of the object, as shown in emails, for example the name of the goal. Only called after
     * {@see checkAccess()} passed.
     */
    abstract public function getTitle(int $idSite, string $referenceId): string;

    /**
     * The absolute URL of the page that shows the object and its conversation. Only called after
     * {@see checkAccess()} passed.
     *
     * A link to one comment adds `comment=<id>` to the URL's hash parameters when the URL uses Matomo's `#?…` hash
     * routing, and the fragment `#comment-<id>` otherwise. The `CommentThread` component understands both.
     */
    abstract public function getUrl(int $idSite, string $referenceId): string;

    /**
     * Whether an email about the conversation may be sent to a user. Called while the comment's author is the current
     * user, for users who have at least view access to the website, after {@see checkAccess()} passed for the
     * author. Override it when an object is only visible to some of the users of a website.
     *
     * @param string $login The user who would receive the email.
     */
    public function isVisibleToUser(int $idSite, string $referenceId, string $login): bool
    {
        return true;
    }
}
