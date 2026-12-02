<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\Notifications;

use Piwik\Container\StaticContainer;
use Piwik\Mail\Transport;
use Psr\Log\LoggerInterface;

/**
 * Runs work after the response was sent, so that a user posting a comment doesn't wait for the emails: the work is
 * kept until PHP shuts down, then the response is completed (RequestFinisher) and the work runs. Where the response
 * can't be completed early (e.g. Apache with mod_php), the work still runs at the end of the request; on the command
 * line (and in tests) it runs right away.
 *
 * Nothing is retried: work lost because the process dies after the response is accepted (see REPORT.md).
 */
class AfterResponse
{
    private RequestFinisher $finisher;

    private LoggerInterface $logger;

    /**
     * @var callable[]
     */
    private array $pending = [];

    private bool $isRegistered = false;

    public function __construct(RequestFinisher $finisher, LoggerInterface $logger)
    {
        $this->finisher = $finisher;
        $this->logger = $logger;
    }

    public function run(callable $work): void
    {
        if ($this->finisher->runsInline()) {
            $this->runSafely($work);
            return;
        }

        $this->pending[] = $work;
        if (!$this->isRegistered) {
            $this->isRegistered = true;
            $this->finisher->onShutdown([$this, 'runPending']);
        }
    }

    /**
     * Completes the response, then runs the work kept so far. Called when PHP shuts down.
     */
    public function runPending(): void
    {
        if (empty($this->pending)) {
            return;
        }
        $this->finisher->finish();

        // the emails of all the work go over one SMTP connection
        StaticContainer::get(Transport::class)->sendBatch(function (): void {
            while ($work = array_shift($this->pending)) {
                $this->runSafely($work);
            }
        });
    }

    /**
     * @return int how many pieces of work are waiting for the end of the request
     */
    public function countPending(): int
    {
        return count($this->pending);
    }

    private function runSafely(callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->logger->error('Comments: work after the response failed: {exception}', ['exception' => $e]);
        }
    }
}
