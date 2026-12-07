<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\UsersManager\UserPreferences;

use Piwik\Plugin\UserPreference;
use Piwik\Settings\FieldConfig;

class HideSegmentDefinitionChangeMessage extends UserPreference
{
    public function getName(): string
    {
        return 'hideSegmentDefinitionChangeMessage';
    }

    public function getType(): ?string
    {
        return FieldConfig::TYPE_BOOL;
    }
}
