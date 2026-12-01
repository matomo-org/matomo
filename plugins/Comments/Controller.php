<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments;

use Piwik\Nonce;
use Piwik\Notification;
use Piwik\Piwik;
use Piwik\Request;
use Piwik\Url;

/**
 * The "Stop watching this conversation" link of the emails. It needs a logged-in user, shows a confirmation, and
 * only stops watching on a POST with a nonce, so following or prefetching the link changes nothing.
 */
class Controller extends \Piwik\Plugin\ControllerAdmin
{
    private const NONCE_NAME = 'Comments.unwatch';

    private ReferenceTypes $referenceTypes;

    private CommentService $comments;

    public function __construct(ReferenceTypes $referenceTypes, CommentService $comments)
    {
        $this->referenceTypes = $referenceTypes;
        $this->comments = $comments;

        parent::__construct();
    }

    public function unwatch(): string
    {
        Piwik::checkUserIsNotAnonymous();

        $request = Request::fromRequest();
        $idSite = $request->getIntegerParameter('idSite');
        $referenceTypeId = $request->getStringParameter('referenceType');
        $referenceId = $request->getStringParameter('referenceId');

        Piwik::checkUserHasViewAccess($idSite);
        $type = $this->referenceTypes->get($referenceTypeId, $referenceId);
        $type->checkAccess($idSite, $referenceId);
        $url = $type->getUrl($idSite, $referenceId);

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            Nonce::checkNonce(self::NONCE_NAME, $request->getStringParameter('nonce', ''));
            $this->comments->setWatching($idSite, $type, $referenceId, Piwik::getCurrentUserLogin(), false);

            $notification = new Notification(Piwik::translate('Comments_StoppedWatchingNotification'));
            $notification->context = Notification::CONTEXT_SUCCESS;
            $notification->type = Notification::TYPE_TRANSIENT;
            Notification\Manager::notify('CommentsStoppedWatching', $notification);

            Url::redirectToUrl($url);
        }

        return $this->renderTemplate('@Comments/unwatch', [
            'referenceTitle' => $type->getTitle($idSite, $referenceId),
            'referenceLabel' => $type->getLabel(),
            'conversationUrl' => $url,
            'idSite' => $idSite,
            'referenceType' => $referenceTypeId,
            'referenceId' => $referenceId,
            'nonce' => Nonce::getNonce(self::NONCE_NAME),
        ]);
    }
}
