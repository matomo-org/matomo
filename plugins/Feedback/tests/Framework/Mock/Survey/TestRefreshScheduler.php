<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Framework\Mock\Survey;

use Piwik\Plugins\Feedback\Survey\RefreshScheduler;

/**
 * Keeps the chosen hour in memory instead of an option, and lets a test pin the random one.
 */
class TestRefreshScheduler extends RefreshScheduler
{
    public ?int $refreshHour = null;

    public int $randomHour = 0;

    public int $randomHourRequests = 0;

    protected function getRandomHour(): int
    {
        $this->randomHourRequests++;

        return $this->randomHour;
    }

    protected function fetchRefreshHour(): ?int
    {
        return $this->refreshHour;
    }

    protected function saveRefreshHour(int $hour): void
    {
        $this->refreshHour = $hour;
    }
}
