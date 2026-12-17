<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Framework\Mock\Survey;

use Piwik\Plugins\Feedback\Survey\CampaignSelector;

/**
 * Describes the current user and installation with public properties.
 */
class TestCampaignSelector extends CampaignSelector
{
    public bool $anonymous = false;
    public bool $superUser = false;

    /**
     * @var array<int, string> role by website ID, noaccess when not listed
     */
    public array $roles = [];

    /**
     * @var string[]
     */
    public array $activatedPlugins = [];

    public bool $premiumPluginActivated = false;

    protected function isUserAnonymous(): bool
    {
        return $this->anonymous;
    }

    protected function hasSuperUserAccess(): bool
    {
        return $this->superUser;
    }

    protected function getRoleForSite(int $idSite): string
    {
        return $this->roles[$idSite] ?? 'noaccess';
    }

    protected function isPluginActivated(string $pluginName): bool
    {
        return in_array($pluginName, $this->activatedPlugins, true);
    }

    protected function hasActivatedPremiumPlugin(): bool
    {
        return $this->premiumPluginActivated;
    }
}
