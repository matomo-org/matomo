<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Framework\Mock\Survey;

use Piwik\Plugins\Feedback\Survey\Cohort;

/**
 * Uses a given installation ID instead of the Marketplace's.
 */
class TestCohort extends Cohort
{
    public string $uniqueId;

    public function __construct(string $uniqueId = 'test-installation')
    {
        $this->uniqueId = $uniqueId;
    }

    protected function getInstallationUniqueId(): string
    {
        return $this->uniqueId;
    }
}
