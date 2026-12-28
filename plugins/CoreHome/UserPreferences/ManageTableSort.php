<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\CoreHome\UserPreferences;

use Piwik\Http\BadRequestException;
use Piwik\Plugin\UserPreference;

/**
 * The sort order of each ManageTable Vue component, as `<tableKey>=<column>.<asc|desc>` entries separated by `;`.
 */
class ManageTableSort extends UserPreference
{
    public const NAME = 'manageTableSort';

    private const MAX_TABLES = 50;

    private const ENTRY_PATTERN = '[A-Za-z0-9.-]{1,64}=[A-Za-z0-9_-]{1,64}\.(?:asc|desc)';

    public function getName(): string
    {
        return self::NAME;
    }

    public function validate($value, string $userLogin): void
    {
        $maxLength = self::MAX_TABLES * (64 + strlen('=') + 64 + strlen('.desc;'));
        $pattern = '/^' . self::ENTRY_PATTERN . '(?:;' . self::ENTRY_PATTERN . '){0,' . (self::MAX_TABLES - 1) . '}$/D';

        if (!is_string($value) || strlen($value) > $maxLength || !preg_match($pattern, $value)) {
            throw new BadRequestException('Invalid value for preference ' . self::NAME);
        }
    }
}
