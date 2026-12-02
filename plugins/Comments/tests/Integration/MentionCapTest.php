<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Integration;

use Piwik\Date;
use Piwik\Piwik;
use Piwik\Plugins\Comments\CommentService;
use Piwik\Plugins\Comments\tests\Framework\CommentsTestCase;
use Piwik\Plugins\UsersManager\Model as UsersModel;

/**
 * One comment mentions at most CommentService::MAX_MENTIONS distinct users, also after an edit.
 *
 * @group Comments
 * @group CommentsIntegration
 */
class MentionCapTest extends CommentsTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $model = new UsersModel();
        for ($i = 1; $i <= 22; $i++) {
            $login = sprintf('member%02d', $i);
            $model->addUser($login, password_hash('x', PASSWORD_DEFAULT), $login . '@example.invalid', Date::now()->subDay(1)->getDatetime());
            $model->addUserAccess($login, 'view', [1]);
        }
        $this->as('write1');
    }

    public function testTheCapIsTwenty(): void
    {
        $this->assertSame(20, CommentService::MAX_MENTIONS);
    }

    public function testTwentyMentionsAreAllowedAndTwentyOneAreNot(): void
    {
        $this->assertNotEmpty($this->addComment($this->mentions(1, 20))['id']);

        $this->expectTooMany(fn () => $this->addComment($this->mentions(1, 21)));
    }

    public function testRepeatedMentionsAndUnknownNamesDontCount(): void
    {
        $text = $this->mentions(1, 20) . ' ' . $this->mentions(1, 20) . ' @nobody @alsonobody';

        $this->assertNotEmpty($this->addComment($text)['id']);
    }

    public function testAnEditCountsTheWholeComment(): void
    {
        $comment = $this->addComment($this->mentions(1, 15));

        // adds 6: 21 in the resulting comment
        $this->expectTooMany(fn () => $this->api->updateComment(1, $comment['id'], $this->mentions(1, 21)));
        // replaces some: 20 in the resulting comment
        $this->assertTrue($this->api->updateComment(1, $comment['id'], $this->mentions(3, 22))['success']);
    }

    public function testTheComposerUsesTheSameCap(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../vue/src/text.ts');
        $this->assertMatchesRegularExpression('/export const MAX_MENTIONS = ' . CommentService::MAX_MENTIONS . ';/', $source);
    }

    private function mentions(int $from, int $to): string
    {
        $mentions = [];
        for ($i = $from; $i <= $to; $i++) {
            $mentions[] = sprintf('@member%02d', $i);
        }

        return 'Hello ' . implode(' ', $mentions);
    }

    private function expectTooMany(callable $call): void
    {
        try {
            $call();
            $this->fail('More than 20 mentions were accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(Piwik::translate('Comments_ErrorTooManyMentions', [20]), $e->getMessage());
        }
    }
}
