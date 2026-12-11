<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback;

use Piwik\Log\LoggerInterface;
use Piwik\Plugins\Feedback\Survey\RefreshScheduler;

class Tasks extends \Piwik\Plugin\Tasks
{
    private RefreshScheduler $refreshScheduler;

    private LoggerInterface $logger;

    public function __construct(RefreshScheduler $refreshScheduler, LoggerInterface $logger)
    {
        $this->refreshScheduler = $refreshScheduler;
        $this->logger = $logger;
    }

    public function schedule()
    {
        // hourly only to check: the refresh itself happens once a day, at a random time
        $this->hourly('scheduleSurveyCampaignsRefresh', null, self::LOWEST_PRIORITY);
    }

    public function scheduleSurveyCampaignsRefresh(): void
    {
        try {
            $this->refreshScheduler->check();
        } catch (\Throwable $e) {
            // must not fail the scheduled run, and Scheduler::executeTask() only catches an \Exception
            $this->logger->warning('Could not refresh the survey campaigns: {message}', [
                'message' => $e->getMessage(),
                'ignoreInScreenWriter' => true,
            ]);
        }
    }
}
