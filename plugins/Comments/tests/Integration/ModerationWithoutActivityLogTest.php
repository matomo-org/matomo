<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Integration;

use Piwik\Plugin\Manager;
use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;

/**
 * Comments works unchanged when the ActivityLog plugin is not installed or not activated (it isn't loaded here).
 *
 * @group Comments
 * @group CommentsIntegration
 */
class ModerationWithoutActivityLogTest extends CommentsTestCase
{
    public function testASuperUserDeletesSomeoneElsesCommentWithoutActivityLog(): void
    {
        // (deactivated: the same as not installed for Comments)
        if (Manager::getInstance()->isPluginActivated('ActivityLog')) {
            Manager::getInstance()->deactivatePlugin('ActivityLog');
        }
        $this->assertFalse(Manager::getInstance()->isPluginActivated('ActivityLog'));

        $this->as('write1');
        $comment = $this->addComment('to be moderated');
        $this->as('superuser');

        $this->assertSame(['success' => true], $this->api->deleteComment(1, $comment['id']));
        $this->assertSame([], $this->thread()['comments']);
    }
}
