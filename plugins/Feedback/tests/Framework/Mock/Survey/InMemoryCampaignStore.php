<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Framework\Mock\Survey;

use Piwik\Plugins\Feedback\Survey\CampaignStore;

/**
 * Keeps the stored list in memory instead of an option.
 */
class InMemoryCampaignStore extends CampaignStore
{
    public ?string $option = null;

    public bool $internetEnabled = true;

    protected function loadOption(): ?string
    {
        return $this->option;
    }

    public function clearCache(): void
    {
    }

    protected function saveOption(string $value): void
    {
        $this->option = $value;
    }

    public function isInternetEnabled(): bool
    {
        return $this->internetEnabled;
    }
}
