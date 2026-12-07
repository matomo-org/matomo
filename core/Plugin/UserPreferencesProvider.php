<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugin;

use Piwik\Container\StaticContainer;

/**
 * Lists the user preferences defined by the `UserPreferences` components of all activated plugins, by the
 * deprecated `usersmanager.user_preference_names` DI entry and by the untyped names core still accepts.
 *
 * @internal
 */
class UserPreferencesProvider
{
    /**
     * Names core accepts with any value until the plugin that uses them defines a class.
     */
    private const UNTYPED_NAMES = [
        // @todo remove in Matomo 7, LoginLdap needs to define a UserPreference class for it by then
        'isLDAPUser',
    ];

    /**
     * @var array<string, UserPreference>|null
     */
    private ?array $classPreferences = null;

    public function getPreference(string $name): ?UserPreference
    {
        $classPreferences = $this->getClassPreferences();
        if (isset($classPreferences[$name])) {
            return $classPreferences[$name];
        }

        if (in_array($name, $this->getUntypedNames(), true)) {
            return $this->makeUntypedPreference($name);
        }

        return null;
    }

    /**
     * @return list<string> Names of all preferences: from classes, untyped core names and the DI entry.
     */
    public function getPreferenceNames(): array
    {
        $names = array_merge(array_keys($this->getClassPreferences()), $this->getUntypedNames());

        return array_values(array_unique($names));
    }

    /**
     * @return list<string>
     */
    private function getUntypedNames(): array
    {
        $names = self::UNTYPED_NAMES;

        /** @var mixed $legacyNames */
        $legacyNames = StaticContainer::get('usersmanager.user_preference_names');
        if (is_array($legacyNames)) {
            $names = array_merge($names, array_values(array_filter($legacyNames, 'is_string')));
        }

        return $names;
    }

    /**
     * @return array<string, UserPreference>
     */
    private function getClassPreferences(): array
    {
        if ($this->classPreferences !== null) {
            return $this->classPreferences;
        }

        $preferences = [];
        foreach (Manager::getInstance()->findMultipleComponents('UserPreferences', UserPreference::class) as $class) {
            $preference = StaticContainer::getContainer()->make($class);
            $name = $preference->getName();

            // a name several plugins define keeps the first definition
            if (!isset($preferences[$name])) {
                $preferences[$name] = $preference;
            }
        }

        return $this->classPreferences = $preferences;
    }

    private function makeUntypedPreference(string $name): UserPreference
    {
        return new class ($name) extends UserPreference {
            public function __construct(private readonly string $name)
            {
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getType(): ?string
            {
                return null;
            }
        };
    }
}
