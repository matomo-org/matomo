<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Exception;

use Piwik\Http\HttpCodeException;

/**
 * Exception for a user who lacks the privileges for an action.
 *
 * Unlike {@link \Piwik\NoAccessException}, it does not lead to the login form. The default code 401 fits a user
 * who must confirm their identity again (password or two-factor code); pass 403 when the action is forbidden for
 * this user.
 *
 * @api
 */
class NoPrivilegesException extends Exception implements HttpCodeException
{
    /**
     * @param string $message The error message.
     * @param int $code The HTTP status code to respond with.
     */
    public function __construct($message, $code = 401)
    {
        parent::__construct($message, $code);
    }
}
