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
 * Used in every test environment, so a test that runs the scheduled tasks never contacts the
 * Marketplace. Tests of the scheduler itself construct it directly.
 */
class InactiveRefreshScheduler extends RefreshScheduler
{
    public function check(): void
    {
    }
}
