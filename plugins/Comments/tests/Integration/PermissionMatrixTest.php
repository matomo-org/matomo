<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Integration;

use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Piwik;

/**
 * Every role against every action of the brief's QA matrix.
 *
 * @group Comments
 * @group CommentsIntegration
 */
class PermissionMatrixTest extends CommentsTestCase
{
    private const ACTIONS = [
        'read', 'post', 'reply', 'editOwn', 'editOther', 'deleteOwn', 'deleteOther', 'react', 'watch', 'mention', 'embed',
    ];

    /**
     * @dataProvider getRoles
     * @param array<string, bool> $expected
     */
    public function testPermissionMatrix(string $role, array $expected): void
    {
        // comments by two other users, one with an attached KPI
        $this->as('admin1');
        $byAdmin = $this->addComment('by admin', 'obj-1', 0, 1, [[
            'report' => 'VisitsSummary_get', 'metric' => 'nb_visits', 'period' => 'day', 'date' => '2026-05-01', 'segment' => '',
        ]]);
        $toDelete = $this->addComment('by admin, to delete');
        $this->as('write1');
        $byWrite = $this->addComment('by write');
        $other = $role === 'admin1' ? $byWrite : $byAdmin;
        $otherToDelete = $role === 'admin1' ? $this->addComment('by write, to delete') : $toDelete;

        // the user's own comment, written while they still had access
        $ownLogin = in_array($role, ['view2', 'anonymous'], true) ? null : $role;
        $own = null;
        if ($ownLogin !== null) {
            $this->as($ownLogin);
            $own = $this->addComment('mine');
        }
        if ($role === 'removed') {
            (new UsersModel())->removeUserAccess('removed', 'view', [1]);
        }
        if ($role === 'deleted') {
            (new UsersModel())->deleteUser('deleted');
            Piwik::postEvent('UsersManager.deleteUser', ['deleted']);
        }

        $this->as($role);
        $results = [
            'read' => $this->can(fn () => $this->thread()),
            'post' => $this->can(fn () => $this->addComment('new')),
            'reply' => $this->can(fn () => $this->addComment('reply', 'obj-1', $other['id'])),
            'editOwn' => $own !== null && $this->can(fn () => $this->api->updateComment(1, $own['id'], 'edited')),
            'editOther' => $this->can(fn () => $this->api->updateComment(1, $other['id'], 'edited')),
            'deleteOwn' => $own !== null && $this->can(fn () => $this->api->deleteComment(1, $own['id'])),
            'deleteOther' => $this->can(fn () => $this->api->deleteComment(1, $otherToDelete['id'])),
            'react' => $this->can(fn () => $this->api->toggleReaction(1, $byAdmin['id'], 'heart')),
            'watch' => $this->can(fn () => $this->api->setWatching(1, self::REF, 'obj-1', 1)),
            'mention' => $this->can(fn () => $this->api->getMentionableUsers(1, self::REF, 'obj-1', 'v')),
            'embed' => $this->can(fn () => $this->api->getEmbeddableReports(1, 'day', '2026-05-01'))
                && $this->can(fn () => $this->api->getEmbed(1, $byAdmin['id'], 0)['available'] === true ?: throw new \Exception('not available')),
        ];

        $this->assertSame(array_combine(self::ACTIONS, array_map(static fn ($a) => $expected[$a], self::ACTIONS)), $results);
    }

    /**
     * @return array<string, array{string, array<string, bool>}>
     */
    public static function getRoles(): array
    {
        $member = [
            'read' => true, 'post' => true, 'reply' => true, 'editOwn' => true, 'editOther' => false,
            'deleteOwn' => true, 'deleteOther' => false, 'react' => true, 'watch' => true, 'mention' => true, 'embed' => true,
        ];
        $none = array_fill_keys(self::ACTIONS, false);

        return [
            'super user' => ['superuser', ['deleteOther' => true] + $member],
            'admin' => ['admin1', $member],
            'write' => ['write1', $member],
            'view' => ['view1', $member],
            'no access to the site' => ['view2', $none],
            'anonymous with view access' => ['anonymous', $none],
            'removed from the site after commenting' => ['removed', $none],
            'deleted user' => ['deleted', $none],
        ];
    }

    public function testSuperUserCanDeleteButNotEditSomeoneElsesComment(): void
    {
        $this->as('view1');
        $comment = $this->addComment('by view1');
        $this->as('superuser');

        $this->assertFalse($this->can(fn () => $this->api->updateComment(1, $comment['id'], 'changed by super user')));
        $this->assertTrue($this->can(fn () => $this->api->deleteComment(1, $comment['id'])));
    }

    public function testCommentsOfARemovedUserStayVisibleToOthers(): void
    {
        $this->as('removed');
        $this->addComment('written before losing access');
        (new UsersModel())->removeUserAccess('removed', 'view', [1]);

        $this->as('view1');
        $thread = $this->thread();
        $this->assertSame('removed', $thread['comments'][0]['author']['name']);
        $this->assertFalse($thread['comments'][0]['author']['isDeleted']);
    }

    public function testWriteMethodsOnlyAcceptPost(): void
    {
        $comment = $this->addComment('hello');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $calls = [
            fn () => $this->addComment('via GET'),
            fn () => $this->api->updateComment(1, $comment['id'], 'via GET'),
            fn () => $this->api->deleteComment(1, $comment['id']),
            fn () => $this->api->toggleReaction(1, $comment['id'], 'heart'),
            fn () => $this->api->setWatching(1, self::REF, 'obj-1', 0),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('A write method accepted a GET request');
            } catch (\Exception $e) {
                $this->assertSame(Piwik::translate('Comments_ErrorPostRequired'), $e->getMessage());
            }
        }

        // reading still works with GET
        $this->assertSame(1, $this->thread()['total']);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->assertTrue($this->api->setWatching(1, self::REF, 'obj-1', 0)['success']);
    }

    public function testAWriteRejectsASessionTokenSentInTheUrlEvenWhenNested(): void
    {
        // e.g. a bulk request (a "get" method) carrying the browser session's token in its URL; nested calls copy
        // their parameters into $_POST, so only the raw query string shows where the token came from
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['QUERY_STRING'] = 'module=API&method=API.getBulkRequest&token_auth=abc&force_api_session=1';
        $_POST['token_auth'] = 'abc';
        try {
            $this->addComment('via a URL token');
            $this->fail('A write with the session token in the URL succeeded');
        } catch (\Exception $e) {
            $this->assertSame(Piwik::translate('Comments_ErrorPostRequired'), $e->getMessage());
        } finally {
            unset($_SERVER['QUERY_STRING'], $_POST['token_auth']);
        }
        $this->assertSame(0, $this->thread()['total']);
    }

    private function can(callable $call): bool
    {
        try {
            $call();

            return true;
        } catch (\Exception $e) {
            return false;
        }
    }
}
