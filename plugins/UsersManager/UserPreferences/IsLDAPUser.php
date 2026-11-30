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

/**
 * Set by LoginLdap for users it synchronises.
 */
class IsLDAPUser extends UserPreference
{
    public function getName(): string
    {
        return 'isLDAPUser';
    }

    public function getType(): ?string
    {
        return FieldConfig::TYPE_BOOL;
    }
}
