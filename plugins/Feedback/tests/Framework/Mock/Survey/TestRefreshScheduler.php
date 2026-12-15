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
 * Keeps the chosen hour in memory instead of an option, lets a test pin the random one, and
 * records what would be spawned instead of running it.
 */
class TestRefreshScheduler extends RefreshScheduler
{
    public ?string $refreshHour = null;

    public int $randomHour = 0;

    public int $randomHourRequests = 0;

    public bool $spawnable = true;

    /**
     * @var string[]
     */
    public array $commands = [];

    /**
     * Called for each spawned command, to stand in for what the command does.
     *
     * @var (callable(): void)|null
     */
    public $onSpawn = null;

    protected function getRandomHour(): int
    {
        $this->randomHourRequests++;

        return $this->randomHour;
    }

    protected function fetchRefreshHour(): ?string
    {
        return $this->refreshHour;
    }

    protected function saveRefreshHour(int $hour): void
    {
        $this->refreshHour = (string) $hour;
    }

    protected function canSpawn(): bool
    {
        return $this->spawnable;
    }

    protected function execute(string $command): void
    {
        $this->commands[] = $command;

        if (null !== $this->onSpawn) {
            ($this->onSpawn)();
        }
    }
}
