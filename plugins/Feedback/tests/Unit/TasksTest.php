<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Feedback\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Log\LoggerInterface;
use Piwik\Plugins\Feedback\Survey\RefreshScheduler;
use Piwik\Plugins\Feedback\Tasks;

/**
 * @group Feedback
 * @group Survey
 */
class TasksTest extends TestCase
{
    public function testAnErrorInTheSurveyRefreshIsLoggedAndDoesNotFailTheScheduledRun(): void
    {
        $scheduler = $this->createMock(RefreshScheduler::class);
        $scheduler->method('check')->willThrowException(new \Error('no database'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->anything(), $this->callback(function (array $context) {
                return 'no database' === $context['message'];
            }));

        (new Tasks($scheduler, $logger))->scheduleSurveyCampaignsRefresh();
    }
}
