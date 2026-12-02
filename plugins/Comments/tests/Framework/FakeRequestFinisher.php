<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\tests\Framework;

use Piwik\Plugins\Comments\Notifications\RequestFinisher;

/**
 * Behaves like a web request: work waits for the shutdown callbacks, which the test runs itself.
 */
class FakeRequestFinisher extends RequestFinisher
{
    /**
     * @var callable[]
     */
    public array $shutdownCallbacks = [];

    public int $finished = 0;

    /**
     * @var callable|null called when the response is completed
     */
    public $onFinish = null;

    public function runsInline(): bool
    {
        return false;
    }

    public function onShutdown(callable $callback): void
    {
        $this->shutdownCallbacks[] = $callback;
    }

    public function finish(): bool
    {
        $this->finished++;
        if ($this->onFinish) {
            ($this->onFinish)();
        }

        return true;
    }

    public function shutdown(): void
    {
        foreach ($this->shutdownCallbacks as $callback) {
            $callback();
        }
    }
}
