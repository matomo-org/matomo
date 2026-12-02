<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\Activity;

use Piwik\Container\StaticContainer;
use Piwik\Piwik;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Plugins\ActivityLog\Activity\Activity;
use Piwik\Plugins\Comments\ReferenceType;
use Piwik\Plugins\Comments\ReferenceTypes;
use Piwik\Plugins\Comments\SiteUsers;
use Piwik\Plugins\SitesManager\API as SitesManagerAPI;
use Piwik\Site;

/**
 * A super user deleted someone else's comment (moderation). Users deleting their own comments are not logged.
 *
 * The entry names who deleted it (the performing user), whose comment it was, the website and the conversation (the
 * kind of object, its title and, while it still exists, its address). It never contains the comment's text: deleted
 * content leaves no trace. Only used when the ActivityLog plugin is installed, which discovers the activities in
 * this directory; Comments doesn't depend on it.
 */
class CommentDeletedByModerator extends Activity
{
    /**
     * ActivityLog indexes existing entries again when this is bumped, so bump it whenever getObject() changes
     */
    protected const OBJECT_INDEX_VERSION = 1;

    private const OBJECT_TYPE = 'comments_conversation';

    protected $eventName = 'Comments.commentDeleted';

    /**
     * @param mixed $eventData [the stored comment before it was deleted]
     * @return array<string, mixed>|false
     */
    public function extractParams($eventData)
    {
        $comment = is_array($eventData) && is_array($eventData[0] ?? null) ? $eventData[0] : null;
        if ($comment === null || !Piwik::hasUserSuperUserAccess()) {
            return false;
        }
        $author = (string) ($comment['login'] ?? '');
        $login = Piwik::getCurrentUserLogin();
        $siteUsers = StaticContainer::get(SiteUsers::class);
        if ($author !== '' && $author === $login && SiteUsers::isSameAccount($siteUsers->registrations([$login]), $login, (string) $comment['created_at'])) {
            // your own comment: not moderation
            return false;
        }

        $idSite = (int) $comment['idsite'];
        $referenceType = (string) $comment['reference_type'];
        $referenceId = (string) $comment['reference_id'];
        $type = $this->referenceType($referenceType, $referenceId);

        return [
            'version' => 'v1',
            'idSite' => $idSite,
            'siteName' => Site::getNameFor($idSite),
            'idComment' => (int) $comment['idcomment'],
            // '' for a comment of a deleted user
            'author' => $author,
            'isReply' => !empty($comment['parent_id']),
            'conversation' => [
                'referenceType' => $referenceType,
                'referenceId' => $referenceId,
                'label' => $type ? $type->getLabel() : $referenceType,
                'title' => $type ? $this->safely(static fn () => $type->getTitle($idSite, $referenceId)) : '',
                'url' => $type ? $this->safely(static fn () => $type->getUrl($idSite, $referenceId)) : '',
            ],
            'items' => [[
                'type' => 'measurable',
                'data' => [
                    'id' => $idSite,
                    'type' => Site::getTypeFor($idSite),
                    'name' => Site::getNameFor($idSite),
                    'urls' => SitesManagerAPI::getInstance()->getSiteUrlsFromId($idSite),
                ],
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $activityData
     * @param string $performingUser
     */
    public function getTranslatedDescription($activityData, $performingUser)
    {
        $author = (string) ($activityData['author'] ?? '');
        $conversation = (array) ($activityData['conversation'] ?? []);
        $description = Piwik::translate(empty($activityData['isReply']) ? 'Comments_ModeratorDeletedCommentActivity' : 'Comments_ModeratorDeletedReplyActivity', [
            $author === '' ? Piwik::translate('Comments_DeletedUser') : $author,
            (string) ($conversation['label'] ?? ''),
            (string) ($conversation['title'] ?? ''),
            (string) ($activityData['siteName'] ?? ''),
        ]);

        // the link only while the object still exists (ActivityLog shows descriptions as text)
        $url = (string) ($conversation['url'] ?? '');
        if ($url !== '' && $this->stillExists((int) ($activityData['idSite'] ?? 0), (string) ($conversation['referenceType'] ?? ''), (string) ($conversation['referenceId'] ?? ''))) {
            $description = Piwik::translate('Comments_ModeratorDeletedActivityWithLink', [$description, $url]);
        }

        return $description;
    }

    /**
     * The conversation the comment was part of, for the activity log's "Filter by item" filter
     *
     * @param array<mixed> $parameters
     * @return array{type: string, id: string, name: ?string, context: ?string}|null
     */
    public function getObject(array $parameters): ?array
    {
        $conversation = $parameters['conversation'] ?? null;
        $idSite = $parameters['idSite'] ?? null;
        if (!is_array($conversation) || !is_scalar($idSite) || !is_scalar($conversation['referenceType'] ?? null) || !is_scalar($conversation['referenceId'] ?? null)) {
            return null;
        }
        $title = $conversation['title'] ?? null;
        $site = $parameters['siteName'] ?? null;

        return [
            'type' => self::OBJECT_TYPE,
            'id' => $idSite . ':' . $conversation['referenceType'] . ':' . $conversation['referenceId'],
            'name' => is_scalar($title) && (string) $title !== '' ? (string) $title : null,
            'context' => is_scalar($site) ? (string) $site : null,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function getObjectTypeLabels(): array
    {
        return [self::OBJECT_TYPE => Piwik::translate('Comments_Conversations')];
    }

    private function referenceType(string $referenceType, string $referenceId): ?ReferenceType
    {
        try {
            return StaticContainer::get(ReferenceTypes::class)->get($referenceType, $referenceId);
        } catch (\Exception $e) {
            return null;
        }
    }

    private function stillExists(int $idSite, string $referenceType, string $referenceId): bool
    {
        if ($idSite <= 0 || !PluginManager::getInstance()->isPluginActivated('Comments')) {
            return false;
        }
        $type = $this->referenceType($referenceType, $referenceId);
        if ($type === null) {
            return false;
        }

        return $this->safely(static fn () => in_array($referenceId, array_map('strval', $type->getExistingReferenceIds($idSite, [$referenceId])), true)) === true;
    }

    /**
     * @return mixed the callback's result, or '' when it fails (the object is gone or can't be read)
     */
    private function safely(callable $callback)
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            return '';
        }
    }
}
