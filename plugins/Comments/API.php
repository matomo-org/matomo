<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments;

use Piwik\Container\StaticContainer;
use Piwik\Period\PeriodValidator;
use Piwik\Piwik;
use Piwik\Plugins\Comments\Embeds\EmbedRenderer;
use Piwik\Plugins\Comments\Embeds\EmbedValidator;
use Piwik\Request\AuthenticationToken;
use Piwik\Plugins\Comments\Embeds\ReportCatalog;

/**
 * The Comments API lets users discuss objects of a website, such as an insight, in threaded conversations: read a
 * thread, add, edit and delete comments and replies, react with emoji, mention team members and watch a conversation
 * to get an email for every new comment.
 *
 * A conversation is identified by the website (`idSite`), a reference type registered by the plugin that owns the
 * object (for example `opportunity`) and the object's id (`referenceId`).
 *
 * Every method needs a logged-in user (never the anonymous user) with at least view access to the website, and the
 * reference type's own check must pass. Methods that change data only accept POST requests.
 *
 * @method static \Piwik\Plugins\Comments\API getInstance()
 */
class API extends \Piwik\Plugin\API
{
    private CommentService $comments;

    private ReferenceTypes $referenceTypes;

    private Dao\CommentDao $commentDao;

    private ReportCatalog $reportCatalog;

    private EmbedValidator $embedValidator;

    private EmbedRenderer $embedRenderer;

    private SiteUsers $siteUsers;

    public function __construct(
        CommentService $comments,
        ReferenceTypes $referenceTypes,
        Dao\CommentDao $commentDao,
        ReportCatalog $reportCatalog,
        EmbedValidator $embedValidator,
        EmbedRenderer $embedRenderer,
        SiteUsers $siteUsers
    ) {
        $this->comments = $comments;
        $this->referenceTypes = $referenceTypes;
        $this->commentDao = $commentDao;
        $this->reportCatalog = $reportCatalog;
        $this->embedValidator = $embedValidator;
        $this->embedRenderer = $embedRenderer;
        $this->siteUsers = $siteUsers;
    }

    /**
     * Returns one page of a conversation: up to 50 top-level comments, each with its replies (oldest first), the
     * number of comments, and whether the current user watches the conversation.
     *
     * A deleted comment is only listed while it has replies, without its text.
     *
     * @param int $idSite The website.
     * @param string $referenceType The kind of object, for example `opportunity`.
     * @param string $referenceId The object's id.
     * @param string $sort `oldest` (default) or `newest` first. Replies are always oldest first.
     * @param int $after For the next page: the `nextCursor` of the previous page.
     * @return array{total: int, watching: bool, sort: string, comments: array<int, array<string, mixed>>, hasMore: bool, nextCursor: int|null}
     */
    public function getComments(int $idSite, string $referenceType, string $referenceId, string $sort = 'oldest', int $after = 0): array
    {
        $type = $this->checkCanReadReference($idSite, $referenceType, $referenceId);
        if (!in_array($sort, [CommentService::SORT_OLDEST, CommentService::SORT_NEWEST], true)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidSort'));
        }

        return $this->comments->getThread($idSite, $type, $referenceId, $sort, max(0, $after), Piwik::getCurrentUserLogin(), Piwik::hasUserSuperUserAccess());
    }

    /**
     * Adds a comment, or a reply when `idParent` is set (a reply to a reply goes under the same top-level comment).
     * `@login` mentions users with access to the website: they get an email and watch the conversation. Everyone
     * watching the conversation gets an email too.
     *
     * Rate limited per user across all websites (`[Comments]` config: by default 25 comments in 5 minutes and 150 in
     * 24 hours, deleted comments included). A range of an attached report can be at most 366 days long.
     *
     * @unsanitized
     * @param int $idSite The website.
     * @param string $referenceType The kind of object, for example `opportunity`.
     * @param string $referenceId The object's id.
     * @param string $content The text, at most 5,000 characters. Plain text only.
     * @param int $idParent The comment to reply to, 0 for a new top-level comment.
     * @param string|array $embeds Up to 3 reports to attach, as a list or its JSON: each with `report` (the
     *                             report's `uniqueId` from getEmbeddableReports), `metric`, `period`, `date`, `segment`
     *                             and, for tables, `limit` (1 to 10).
     * @return array{success: bool, comment: array<string, mixed>}
     */
    public function addComment(int $idSite, string $referenceType, string $referenceId, string $content, int $idParent = 0, $embeds = ''): array
    {
        $type = $this->checkCanWriteReference($idSite, $referenceType, $referenceId);

        $comment = $this->comments->add($idSite, $type, $referenceId, $content, $idParent, $embeds, Piwik::getCurrentUserLogin(), Piwik::hasUserSuperUserAccess());

        return ['success' => true, 'comment' => $comment];
    }

    /**
     * Changes the text of one of your own comments. Attached reports stay. Sends no emails: a mention added by the
     * edit is shown, but the user isn't notified (post a reply to notify someone).
     *
     * @unsanitized
     * @param int $idSite The website the comment belongs to.
     * @param int $idComment The comment.
     * @param string $content The new text, at most 5,000 characters.
     * @return array{success: bool, comment: array<string, mixed>}
     */
    public function updateComment(int $idSite, int $idComment, string $content): array
    {
        [$comment] = $this->checkCanWriteComment($idSite, $idComment);
        $login = Piwik::getCurrentUserLogin();
        if (!$this->isAuthor($comment, $login)) {
            throw new \Exception(Piwik::translate('Comments_ErrorEditOwnOnly'));
        }

        $updated = $this->comments->update($idSite, $comment, $content, $login, Piwik::hasUserSuperUserAccess());

        return ['success' => true, 'comment' => $updated];
    }

    /**
     * Deletes a comment: your own, or any comment as a super user. A comment with replies stays as "This comment was
     * deleted" so the replies keep their context.
     *
     * @param int $idSite The website the comment belongs to.
     * @param int $idComment The comment.
     * @return array{success: bool}
     */
    public function deleteComment(int $idSite, int $idComment): array
    {
        [$comment] = $this->checkCanWriteComment($idSite, $idComment);
        if (!$this->isAuthor($comment, Piwik::getCurrentUserLogin()) && !Piwik::hasUserSuperUserAccess()) {
            throw new \Exception(Piwik::translate('Comments_ErrorDeleteNotAllowed'));
        }

        $this->comments->delete($idSite, $comment);

        return ['success' => true];
    }

    /**
     * Adds your reaction to a comment, or removes it when you already reacted with that emoji.
     *
     * @param int $idSite The website the comment belongs to.
     * @param int $idComment The comment.
     * @param string $emoji The reaction's code: `thumbsup`, `heart`, `smile`, `tada` or `eyes`.
     * @return array{success: bool, reactions: array<int, array<string, mixed>>} the comment's reactions now
     */
    public function toggleReaction(int $idSite, int $idComment, string $emoji): array
    {
        [$comment] = $this->checkCanWriteComment($idSite, $idComment);
        if (!Reactions::isValid($emoji)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidReaction'));
        }

        return ['success' => true, 'reactions' => $this->comments->toggleReaction($idSite, $comment, $emoji, Piwik::getCurrentUserLogin(), Piwik::hasUserSuperUserAccess())];
    }

    /**
     * Watches a conversation (an email for each new comment) or stops watching it. Once stopped, commenting or
     * being mentioned does not watch it again automatically.
     *
     * @param int $idSite The website.
     * @param string $referenceType The kind of object.
     * @param string $referenceId The object's id.
     * @param int|bool|string $watching `1` to watch, `0` to stop watching.
     * @return array{success: bool}
     */
    public function setWatching(int $idSite, string $referenceType, string $referenceId, $watching): array
    {
        $type = $this->checkCanWriteReference($idSite, $referenceType, $referenceId);
        if (!in_array((string) $watching, ['0', '1', 'true', 'false'], true) && !is_bool($watching)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidWatching'));
        }
        $watching = $watching === true || (string) $watching === '1' || (string) $watching === 'true';

        $this->comments->setWatching($idSite, $type, $referenceId, Piwik::getCurrentUserLogin(), $watching);

        return ['success' => true];
    }

    /**
     * Returns up to 10 users who can be mentioned in a conversation of the website (users with at least view access,
     * super users and the current user included), matching what was typed after `@`. Returns logins only, never email
     * addresses.
     *
     * @param int $idSite The website.
     * @param string $referenceType The kind of object.
     * @param string $referenceId The object's id.
     * @param string $query What was typed after `@`.
     * @return array<int, array{login: string, name: string}>
     */
    public function getMentionableUsers(int $idSite, string $referenceType, string $referenceId, string $query = ''): array
    {
        $this->checkCanReadReference($idSite, $referenceType, $referenceId);

        return $this->comments->getMentionableUsers($idSite, $query);
    }

    /**
     * Returns the reports of the website that can be attached to a comment, for a period and date: reports without a
     * dimension are attached as a KPI (one metric with its sparkline), the others as a table of their top rows.
     *
     * @param int $idSite The website.
     * @param string $period The period the reports are listed for.
     * @param string $date The date the reports are listed for.
     * @return array{periods: string[], maxRangeDays: int, reports: array<int, array{uniqueId: string, name: string, category: string, subcategory: string, type: string, metrics: array<int, array{id: string, name: string}>}>}
     *         `periods`: the periods enabled in Matomo's UI (only those can be attached); `maxRangeDays`: the longest
     *         date range that can be attached.
     */
    public function getEmbeddableReports(int $idSite, string $period = 'day', string $date = 'yesterday'): array
    {
        $this->checkCanRead($idSite);

        $reports = [];
        foreach ($this->reportCatalog->getReports($idSite, $period, $date) as $report) {
            if (empty($report['uniqueId'])) {
                continue;
            }
            $metrics = [];
            foreach (ReportCatalog::metricsOf($report) as $id => $name) {
                $metrics[] = ['id' => $id, 'name' => $name];
            }
            $reports[] = [
                'uniqueId' => (string) $report['uniqueId'],
                'name' => (string) $report['name'],
                'category' => (string) ($report['category'] ?? ''),
                'subcategory' => (string) ($report['subcategory'] ?? ''),
                'type' => ReportCatalog::embedTypeOf($report),
                'metrics' => $metrics,
            ];
        }

        return [
            'periods' => array_values((new PeriodValidator())->getPeriodsAllowedForUI()),
            'maxRangeDays' => EmbedValidator::MAX_RANGE_DAYS,
            'reports' => $reports,
        ];
    }

    /**
     * Returns the live data of a report attached to a comment, read with your own permissions for the period, date
     * and segment frozen when the comment was posted. `available` is false when the report no longer exists, its
     * plugin is deactivated, the segment is invalid or you may not see it.
     *
     * @param int $idSite The website the comment belongs to.
     * @param int $idComment The comment.
     * @param int $index The position of the report in the comment (0 to 2).
     * @return array<string, mixed>
     */
    public function getEmbed(int $idSite, int $idComment, int $index): array
    {
        $this->checkCanRead($idSite);
        [$comment] = $this->loadComment($idSite, $idComment);
        if ($index < 0 || $index >= EmbedValidator::MAX_EMBEDS) {
            return ['available' => false];
        }

        return $this->comments->getEmbed($idSite, $comment, $index);
    }

    /**
     * Returns the live data a report would show once attached, for the preview while choosing it. Takes the same
     * parameters as an embed of addComment and checks them the same way; nothing is stored.
     *
     * @unsanitized
     * @param int $idSite The website.
     * @param string|array $embed The report to preview: `report`, `metric`, `period`, `date`, `segment` and, for a
     *                            table, `limit` (as a list item of addComment's `embeds`, or its JSON).
     * @return array<string, mixed> as getEmbed
     */
    public function previewEmbed(int $idSite, $embed): array
    {
        $this->checkCanRead($idSite);
        if (is_string($embed)) {
            $embed = json_decode($embed, true);
        }
        if (!is_array($embed)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidEmbed'));
        }

        $normalised = $this->embedValidator->normalise($idSite, [$embed]);

        return $this->embedRenderer->render($idSite, $normalised[0]);
    }

    /**
     * Where a comment is listed, so a link to it (e.g. from an email) can load its page directly, however far down
     * the conversation it is: its top-level comment and the `after` cursor of the getComments page that lists it, in
     * the given sort order. `found` is false when the comment isn't listed in the conversation (unknown, of another
     * conversation or website, or deleted).
     *
     * @param int $idSite The website.
     * @param string $referenceType The kind of object.
     * @param string $referenceId The object's id.
     * @param int $idComment The comment the link points to (a top-level comment or a reply).
     * @param string $sort `oldest` (default) or `newest`, as for getComments.
     * @return array{found: bool, idComment?: int, topLevelId?: int, after?: int}
     */
    public function getCommentLocation(int $idSite, string $referenceType, string $referenceId, int $idComment, string $sort = 'oldest'): array
    {
        $type = $this->checkCanReadReference($idSite, $referenceType, $referenceId);
        if (!in_array($sort, [CommentService::SORT_OLDEST, CommentService::SORT_NEWEST], true)) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorInvalidSort'));
        }

        $location = $this->comments->locate($idSite, $type, $referenceId, $idComment, $sort);

        return $location === null ? ['found' => false] : ['found' => true] + $location;
    }

    /**
     * Whether the current user wrote the comment: same login, and the account registered no later than the comment
     * was written (a deleted user's login created again later is another person).
     *
     * @param array<string, mixed> $comment
     */
    private function isAuthor(array $comment, string $login): bool
    {
        if ((string) $comment['login'] === '' || (string) $comment['login'] !== $login) {
            return false;
        }

        return SiteUsers::isSameAccount($this->siteUsers->registrations([$login]), $login, (string) $comment['created_at']);
    }

    /**
     * Logged in (anonymous is never allowed, even with view access) with at least view access.
     */
    private function checkCanRead(int $idSite): void
    {
        Piwik::checkUserIsNotAnonymous();
        Piwik::checkUserHasViewAccess($idSite);
    }

    private function checkCanReadReference(int $idSite, string $referenceType, string $referenceId): ReferenceType
    {
        $this->checkCanRead($idSite);
        $type = $this->referenceTypes->get($referenceType, $referenceId);
        $type->checkAccess($idSite, $referenceId);

        return $type;
    }

    private function checkCanWriteReference(int $idSite, string $referenceType, string $referenceId): ReferenceType
    {
        $type = $this->checkCanReadReference($idSite, $referenceType, $referenceId);
        $this->checkIsPostRequest();

        return $type;
    }

    /**
     * @return array{0: array<string, mixed>, 1: ReferenceType} the comment, not deleted, and its reference type
     */
    private function checkCanWriteComment(int $idSite, int $idComment): array
    {
        $this->checkCanRead($idSite);
        $this->checkIsPostRequest();
        [$comment, $type] = $this->loadComment($idSite, $idComment);
        if (!empty($comment['deleted_at'])) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorCommentDeleted'));
        }

        return [$comment, $type];
    }

    /**
     * The comment of this website, after its reference passed the reference type's check. A comment of another
     * website is "not found", as if it did not exist.
     *
     * @return array{0: array<string, mixed>, 1: ReferenceType}
     */
    private function loadComment(int $idSite, int $idComment): array
    {
        $comment = $idComment > 0 ? $this->commentDao->get($idSite, $idComment) : null;
        if ($comment === null) {
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorCommentNotFound'));
        }

        try {
            $type = $this->referenceTypes->get((string) $comment['reference_type'], (string) $comment['reference_id']);
        } catch (\InvalidArgumentException $e) {
            // its plugin was deactivated
            throw new \InvalidArgumentException(Piwik::translate('Comments_ErrorCommentNotFound'));
        }
        $type->checkAccess($idSite, (string) $comment['reference_id']);

        return [$comment, $type];
    }

    /**
     * Changes only through POST requests. Together with Matomo's rule that a session token is only accepted for
     * such methods when it is sent in the POST body, this protects them against cross-site requests (also when
     * nested in a bulk request).
     */
    private function checkIsPostRequest(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        if ($method === null) {
            // not an HTTP request (console, scheduled task)
            return;
        }
        if (strtoupper((string) $method) !== 'POST') {
            throw new \Exception(Piwik::translate('Comments_ErrorPostRequired'));
        }
        // A browser session's token must come in the POST body, also when this call is nested in another request (a
        // bulk request is a "get" method, for which core accepts the session token in the URL). Nested calls copy
        // their parameters into $_GET and $_POST, so the untouched query string of the HTTP request decides.
        parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $query);
        $token = StaticContainer::get(AuthenticationToken::class);
        if (isset($query['token_auth']) && (!empty($query['force_api_session']) || $token->isSessionToken() || !$token->wasTokenAuthProvidedSecurely())) {
            throw new \Exception(Piwik::translate('Comments_ErrorPostRequired'));
        }
    }
}
