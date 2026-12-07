<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugin;

use Piwik\Settings\FieldConfig;

/**
 * Base class for a per-user preference stored and read through `UsersManager.setUserPreference` and
 * `UsersManager.getUserPreference`.
 *
 * Plugins define a preference by adding a class that extends this one to their `UserPreferences` directory. The
 * class is created through the DI container, so dependencies can be injected into its constructor.
 * A value that {@link isValidValue()} does not accept, or that {@link validate()} rejects, is not stored. When a
 * stored value does not match the type, the default value is read instead. Values are not converted to the type.
 * They are stored by UsersManager and deleted together with the user, not when the defining plugin is uninstalled.
 *
 * **Example**
 *
 *     namespace Piwik\Plugins\MyPlugin\UserPreferences;
 *
 *     class CompactView extends \Piwik\Plugin\UserPreference
 *     {
 *         public function getName(): string
 *         {
 *             return 'myPluginCompactView';
 *         }
 *
 *         public function getType(): ?string
 *         {
 *             return \Piwik\Settings\FieldConfig::TYPE_BOOL;
 *         }
 *     }
 *
 * @api
 * @since 6.1.0
 */
abstract class UserPreference
{
    /**
     * Returns the name the preference is stored and requested under. It must not contain an underscore.
     */
    abstract public function getName(): string;

    /**
     * Returns the type of the value, one of the `FieldConfig::TYPE_*` constants, or `null` to accept any value.
     */
    public function getType(): ?string
    {
        return FieldConfig::TYPE_STRING;
    }

    /**
     * Returns the value used when the user has not stored one, or the stored one does not match the type.
     *
     * @param string $userLogin The user the preference is read for.
     * @return mixed The default value, or `false` when there is none.
     */
    public function getDefaultValue(string $userLogin)
    {
        return false;
    }

    /**
     * Checks a value before it is stored, after it matched the type. Throw a `Piwik\Http\BadRequestException` to
     * reject it, so API clients get a 400 error. Stored values are not checked again when they are read.
     *
     * @param mixed $value A value that matches the type.
     * @param string $userLogin The user the value is stored for, not necessarily the current user.
     */
    public function validate($value, string $userLogin): void
    {
    }

    /**
     * Returns whether a value matches the preference's type. A string accepts any string or number, an integer
     * or float any numeric value, and a boolean `true`, `false`, `0`, `1`, `'0'` or `'1'`.
     *
     * @param mixed $value
     */
    final public function isValidValue($value): bool
    {
        $isStringOrNumber = is_string($value) || is_int($value) || is_float($value);

        return match ($this->getType()) {
            null => true,
            FieldConfig::TYPE_STRING => $isStringOrNumber,
            FieldConfig::TYPE_INT, FieldConfig::TYPE_FLOAT => $isStringOrNumber && is_numeric($value),
            FieldConfig::TYPE_BOOL => in_array($value, [true, false, 0, 1, '0', '1'], true),
            FieldConfig::TYPE_ARRAY => is_array($value),
            default => false,
        };
    }
}
