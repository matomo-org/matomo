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
 * The reactions users can add to a comment. Stored by short code; extend the list to offer more.
 */
final class Reactions
{
    /**
     * Short code => emoji, in display order.
     */
    public const EMOJI = [
        'thumbsup' => '👍',
        'heart' => '❤️',
        'smile' => '😄',
        'tada' => '🎉',
        'eyes' => '👀',
    ];

    public static function isValid(string $code): bool
    {
        return isset(self::EMOJI[$code]);
    }
}
