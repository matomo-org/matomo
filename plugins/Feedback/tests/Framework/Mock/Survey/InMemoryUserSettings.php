<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Framework\Mock\Survey;

use Piwik\Settings\Storage\UserScopedSettingsAccessManager;

class InMemoryUserSettings extends UserScopedSettingsAccessManager
{
    /**
     * @var array<string, array<string, mixed>> by "plugin/login"
     */
    public array $values = [];

    public int $getAllCalls = 0;

    public int $setCalls = 0;

    public function getAll(string $pluginName, string $userLogin): array
    {
        $this->getAllCalls++;

        return $this->values[$pluginName . '/' . $userLogin] ?? [];
    }

    public function set(string $pluginName, string $userLogin, string $key, $value): void
    {
        $this->setCalls++;
        $this->values[$pluginName . '/' . $userLogin][$key] = $value;
    }
}
