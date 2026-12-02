<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments\Notifications;

use Piwik\Common;
use Piwik\Session;

/**
 * Ends the HTTP response before slow work (emails) runs, where the server allows it. A separate class so that tests
 * can replace it.
 */
class RequestFinisher
{
    /**
     * Whether work is done right away instead of after the response: on the command line (and so in tests) there is
     * no response to wait for.
     */
    public function runsInline(): bool
    {
        return Common::isPhpCliMode();
    }

    /**
     * Runs the callback when PHP shuts down, after the response was produced.
     */
    public function onShutdown(callable $callback): void
    {
        register_shutdown_function($callback);
    }

    /**
     * Sends the response to the client and closes the connection: output buffers are flushed, the session is closed
     * (it would block the user's next requests) and PHP-FPM or LiteSpeed is told the response is complete. Elsewhere
     * (e.g. Apache with mod_php) the client waits until the request ends, as before.
     *
     * @return bool whether the client got the complete response already
     */
    public function finish(): bool
    {
        // the work after the response must not stop when the client disconnects
        ignore_user_abort(true);

        while (ob_get_level() > 0) {
            if (!@ob_end_flush()) {
                break;
            }
        }
        @flush();

        try {
            Session::close();
        } catch (\Throwable $e) {
            // no session (API request with a token)
        }

        if (function_exists('fastcgi_finish_request')) {
            return fastcgi_finish_request();
        }
        if (function_exists('litespeed_finish_request')) {
            return litespeed_finish_request();
        }

        return false;
    }
}
