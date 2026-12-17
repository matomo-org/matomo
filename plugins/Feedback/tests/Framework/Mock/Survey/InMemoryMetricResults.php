<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Framework\Mock\Survey;

use Piwik\Plugins\Feedback\Survey\MetricResults;

/**
 * Keeps the metric results in memory instead of an option.
 */
class InMemoryMetricResults extends MetricResults
{
    public ?string $option = null;
    public int $loads = 0;

    protected function loadOption(): ?string
    {
        $this->loads++;

        return $this->option;
    }

    protected function saveOption(string $value): void
    {
        $this->option = $value;
    }
}
