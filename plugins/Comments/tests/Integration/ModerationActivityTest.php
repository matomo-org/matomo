<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Integration;

use Piwik\API\Proxy;
use Piwik\Common;
use Piwik\Db;
use Piwik\Plugin\Manager;
use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;
use Piwik\Plugins\Comments\tests\Framework\TestReferenceType;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Tests\Framework\TestingEnvironmentManipulator;

/**
 * A super user deleting someone else's comment is an Activity Log entry, without the comment's text. Deleting your
 * own comment is not logged.
 *
 * @group Comments
 * @group CommentsIntegration
 */
class ModerationActivityTest extends CommentsTestCase
{
    private const TYPE = 'Comments/CommentDeletedByModerator';

    private const SECRET = 'This text must never reach the activity log';

    private static function hasActivityLog(): bool
    {
        return is_file(Manager::getPluginDirectory('ActivityLog') . '/ActivityLog.php');
    }

    public static function setUpBeforeClass(): void
    {
        // ActivityLog is not one of the plugins a test loads by default
        if (self::hasActivityLog()) {
            self::$fixture->extraPluginsToLoad[] = 'ActivityLog';
            TestingEnvironmentManipulator::$extraPluginsToLoad = self::$fixture->extraPluginsToLoad;
        }

        parent::setUpBeforeClass();

        if (self::hasActivityLog()) {
            $pluginManager = Manager::getInstance();
            $pluginManager->installLoadedPlugins();
            $pluginManager->activatePlugin('ActivityLog');
        }
    }

    public static function tearDownAfterClass(): void
    {
        // the other test classes run without ActivityLog
        if (self::hasActivityLog() && Manager::getInstance()->isPluginActivated('ActivityLog')) {
            Manager::getInstance()->deactivatePlugin('ActivityLog');
        }
        TestingEnvironmentManipulator::$extraPluginsToLoad = [];
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        if (!self::hasActivityLog()) {
            $this->markTestSkipped('ActivityLog is not installed');
        }
        Db::query('DELETE FROM ' . Common::prefixTable('activity_log'));
        TestReferenceType::$deleted = [];
    }

    public function tearDown(): void
    {
        TestReferenceType::$deleted = [];
        parent::tearDown();
    }

    public function testASuperUserDeletingSomeoneElsesCommentIsLoggedWithoutItsText(): void
    {
        $this->as('write1');
        $comment = $this->addComment(self::SECRET . ' @view1');

        $this->as('superuser');
        $this->api->deleteComment(1, $comment['id']);

        $entries = $this->entries();
        $this->assertCount(1, $entries);
        $entry = $entries[0];
        $this->assertSame('superuser', $entry['user_login']);
        $this->assertSame('deleted a comment by write1 in the conversation about the test object "Test object obj-1 <b>bold</b>" (Site One): '
            . (new TestReferenceType())->getUrl(1, 'obj-1'), $entry['description']);
        $this->assertSame('write1', $entry['parameters']['author']);
        $this->assertSame(1, $entry['parameters']['idSite']);
        $this->assertSame('testobject', $entry['parameters']['conversation']['referenceType']);
        $this->assertSame('measurable', $entry['parameters']['items'][0]['type']);

        // no trace of the text: not in the entry, not in the stored row of the log, not in the deleted comment
        $this->assertStringNotContainsString(self::SECRET, json_encode($entry));
        $this->assertStringNotContainsString(self::SECRET, (string) Db::fetchOne('SELECT GROUP_CONCAT(parameters) FROM ' . Common::prefixTable('activity_log')));
        $this->assertSame('', (string) Db::fetchOne('SELECT content FROM ' . Common::prefixTable('comment') . ' WHERE idcomment = ?', [$comment['id']]));
    }

    public function testDeletingAReplyOfADeletedUserIsLoggedAsSuch(): void
    {
        $this->as('write1');
        $parent = $this->addComment('parent');
        $this->as('deleted');
        $reply = $this->addComment('a reply', 'obj-1', $parent['id']);
        (new UsersModel())->deleteUser('deleted');
        \Piwik\Piwik::postEvent('UsersManager.deleteUser', ['deleted']);

        $this->as('superuser');
        $this->api->deleteComment(1, $reply['id']);

        $this->assertStringStartsWith('deleted a reply by Deleted user in the conversation about the test object', $this->entries()[0]['description']);
    }

    public function testTheLinkIsOnlyShownWhileTheObjectExists(): void
    {
        $this->as('write1');
        $comment = $this->addComment('about obj-2', 'obj-2');
        $this->as('superuser');
        $this->api->deleteComment(1, $comment['id']);
        TestReferenceType::$deleted = ['obj-2'];

        $this->assertSame('deleted a comment by write1 in the conversation about the test object "Test object obj-2 <b>bold</b>" (Site One)', $this->entries()[0]['description']);
    }

    public function testOwnDeletesAreNotLogged(): void
    {
        $this->as('write1');
        $mine = $this->addComment('mine');
        $this->api->deleteComment(1, $mine['id']);

        $this->as('superuser');
        $own = $this->addComment('the super user\'s own');
        $this->api->deleteComment(1, $own['id']);

        $this->assertSame([], $this->entries());
    }

    public function testAnAdminCannotDeleteOthersCommentsAndNothingIsLogged(): void
    {
        $this->as('write1');
        $comment = $this->addComment('not yours');

        $this->as('admin1');
        try {
            $this->api->deleteComment(1, $comment['id']);
            $this->fail('An admin deleted another user\'s comment');
        } catch (\Exception $e) {
            $this->assertSame(\Piwik\Piwik::translate('Comments_ErrorDeleteNotAllowed'), $e->getMessage());
        }

        $this->as('superuser');
        $this->assertSame([], $this->entries());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function entries(): array
    {
        $entries = Proxy::getInstance()->call('\\Piwik\\Plugins\\ActivityLog\\API', 'getEntries', ['limit' => -1]);

        return array_values(array_filter($entries, static fn (array $entry): bool => $entry['type'] === self::TYPE));
    }
}
