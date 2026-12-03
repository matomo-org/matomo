<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\Comments\Notifications\RecipientCalculator;

/**
 * @group Comments
 * @group CommentsUnit
 */
class RecipientCalculatorTest extends TestCase
{
    private RecipientCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new RecipientCalculator();
    }

    public function testMentionedUsersGetTheMentionEmailAndWatchersTheCommentEmail(): void
    {
        $result = $this->calculator->compute('author', ['anna'], ['bob', 'carl'], static fn (): bool => true, true);

        $this->assertSame(['mention' => ['anna'], 'comment' => ['bob', 'carl']], $result);
    }

    public function testTheAuthorNeverGetsAnEmail(): void
    {
        $result = $this->calculator->compute('author', ['author', 'anna'], ['author', 'bob'], static fn (): bool => true, true);

        $this->assertSame(['mention' => ['anna'], 'comment' => ['bob']], $result);
    }

    public function testAWatcherWhoIsMentionedOnlyGetsTheMentionEmail(): void
    {
        $result = $this->calculator->compute('author', ['anna'], ['anna', 'bob'], static fn (): bool => true, true);

        $this->assertSame(['mention' => ['anna'], 'comment' => ['bob']], $result);
    }

    public function testUsersWithoutAccessGetNothing(): void
    {
        $canReceive = static fn (string $login): bool => $login !== 'removed';
        $result = $this->calculator->compute('author', ['removed', 'anna'], ['removed', 'bob'], $canReceive, true);

        $this->assertSame(['mention' => ['anna'], 'comment' => ['bob']], $result);
    }

    public function testAMentionedUserWithoutAccessWhoWatchesGetsNoCommentEmailEither(): void
    {
        $canReceive = static fn (string $login): bool => $login !== 'removed';
        $result = $this->calculator->compute('author', ['removed'], ['removed'], $canReceive, true);

        $this->assertSame(['mention' => [], 'comment' => []], $result);
    }

    public function testWithoutANewCommentOnlyTheMentionedUsersAreNotified(): void
    {
        $result = $this->calculator->compute('author', ['anna'], ['bob'], static fn (): bool => true, false);

        $this->assertSame(['mention' => ['anna'], 'comment' => []], $result);
    }

    public function testDuplicatesAndDeletedAuthorsAreIgnored(): void
    {
        $result = $this->calculator->compute('', ['anna', 'anna', ''], ['bob', 'bob', ''], static fn (): bool => true, true);

        $this->assertSame(['mention' => ['anna'], 'comment' => ['bob']], $result);
    }
}
