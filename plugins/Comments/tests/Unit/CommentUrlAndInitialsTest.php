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
use Piwik\Plugins\Comments\CommentFormatter;
use Piwik\Plugins\Comments\Notifications\Notifier;

/**
 * @group Comments
 * @group CommentsUnit
 */
class CommentUrlAndInitialsTest extends TestCase
{
    public function testCommentUrlAddsAHashParameterToMatomoHashRouting(): void
    {
        $this->assertSame(
            'https://matomo.example/index.php?module=CoreHome#?idSite=1&opportunityId=4&comment=12',
            Notifier::commentUrl('https://matomo.example/index.php?module=CoreHome#?idSite=1&opportunityId=4', 12)
        );
    }

    public function testCommentUrlUsesAFragmentOtherwise(): void
    {
        $this->assertSame('https://example.org/page#comment-12', Notifier::commentUrl('https://example.org/page', 12));
        $this->assertSame('https://example.org/page#comment-12', Notifier::commentUrl('https://example.org/page#top', 12));
    }

    /**
     * @dataProvider getInitials
     */
    public function testInitials(string $login, string $expected): void
    {
        $this->assertSame($expected, CommentFormatter::initials($login));
    }

    /**
     * @return array<int, array{string, string}>
     */
    public static function getInitials(): array
    {
        return [
            ['root', 'R'],
            ['jane.doe', 'JD'],
            ['mike@example.com', 'M'],
            ['über_admin', 'ÜA'],
            ['--', '-'],
        ];
    }
}
