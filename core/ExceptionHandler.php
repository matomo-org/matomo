<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik;

use Piwik\Exception\DI\DependencyException;
use Exception;
use Piwik\API\Request;
use Piwik\API\ResponseBuilder;
use Piwik\Container\ContainerDoesNotExistException;
use Piwik\Container\StaticContainer;
use Piwik\Db\Adapter;
use Piwik\Exception\IRedirectException;
use Piwik\Http\HttpCodeException;
use Piwik\Http\SecurityHeaders;
use Piwik\Plugins\CoreAdminHome\CustomLogo;
use Piwik\Plugins\Monolog\Processor\ExceptionToTextProcessor;
use Piwik\Log\LoggerInterface;

/**
 * Contains Piwik's uncaught exception handler.
 */
class ExceptionHandler
{
    public static function setUp()
    {
        set_exception_handler(['Piwik\ExceptionHandler', 'handleException']);
    }

    /**
     * @param Exception|\Throwable $exception
     */
    public static function handleException($exception)
    {
        if (Common::isPhpCliMode()) {
            self::dieWithCliError($exception);
        }

        self::dieWithHtmlErrorPage($exception);
    }

    /**
     * @param Exception|\Throwable $exception
     */
    public static function dieWithCliError($exception)
    {
        self::logException($exception);

        $message = $exception->getMessage();

        if (!method_exists($exception, 'isHtmlMessage') || !$exception->isHtmlMessage()) {
            $message = strip_tags(str_replace('<br />', PHP_EOL, $message));
        }

        $message = sprintf(
            "Uncaught exception in %s line %d:\n%s\n",
            $exception->getFile(),
            $exception->getLine(),
            ExceptionToTextProcessor::getMessageAndWholeBacktrace($exception)
        );

        echo $message;

        exit(1);
    }

    /**
     * @param Exception|\Throwable $exception
     */
    public static function dieWithHtmlErrorPage($exception)
    {
        // Set an appropriate HTTP response code.
        switch (true) {
            case ($exception instanceof HttpCodeException && $exception->getCode() > 0):
                // For these exception types, use the exception-provided error code.
                http_response_code($exception->getCode());
                break;
            case ($exception instanceof \Piwik\Exception\NotYetInstalledException):
                http_response_code(404);
                break;
            default:
                http_response_code(500);
        }

        // Log the error with an appropriate loglevel.
        switch (true) {
            case ($exception instanceof HttpCodeException && $exception->getCode() >= 400 && $exception->getCode() < 500):
                // Log exceptions, resulting in 4xx HTTP status code, only at debug level
                self::logException($exception, Log::DEBUG);
                break;
            default:
                self::logException($exception);
        }

        // no content type here: only getErrorResponse() knows whether this response is an error
        // page or API output, and both send their own
        try {
            echo self::getErrorResponse($exception);
        } catch (Exception $e) {
            // When there are failures while generating the HTML error response itself,
            // we simply print out the error message instead.
            if ('' === Common::getSentHeader('Content-Type')) {
                Common::sendHeader('Content-Type: text/html; charset=utf-8');
            }

            echo $exception->getMessage();
        }

        exit(1);
    }

    /**
     * Returns the message to show for an exception in a response that prints no backtrace.
     */
    public static function getMessageForResponse(\Throwable $exception): string
    {
        // an exception that wraps another one usually repeats its message
        for ($e = $exception; null !== $e; $e = $e->getPrevious()) {
            if (Adapter::isAccountLimitError($e)) {
                return Piwik::translate('General_ExceptionDatabaseResourceLimit');
            }
        }

        return self::redactForDisplay($exception->getMessage());
    }

    /**
     * Rewrites the token, the salt, the root path and the database account in text shown to users or written to the log.
     *
     * The configured credentials are not looked for: replacing them would show whether a value in the text is one.
     */
    public static function redactForDisplay(string $text): string
    {
        $text = self::replaceValues($text, [
            'tokenauth'   => Piwik::getCurrentUserTokenAuth(),
            'generalSalt' => SettingsPiwik::getSalt(),
        ]);

        // the database server writes the account as 'user'@'host', whatever language it uses
        return preg_replace("/'[^']*'@'/", "'dbuser'@'", $text) ?? $text;
    }

    /**
     * @deprecated since 5.14.4, will be removed in Matomo 7. Use redactForDebugOutput() or redactForDisplay() instead.
     */
    public static function replaceSensitiveValues(string $message): string
    {
        return self::redactForDebugOutput($message);
    }

    /**
     * Rewrites the token, the salt, the root path and the configured credentials in output that prints backtraces:
     * development mode, PIWIK_PRINT_ERROR_BACKTRACE and the command line.
     *
     * For any other text shown to users or written to the log, use redactForDisplay().
     */
    public static function redactForDebugOutput(string $message): string
    {
        $dbConfig = Db::getDatabaseConfig();

        $valuesToReplace = [
            'tokenauth'   => Piwik::getCurrentUserTokenAuth(),
            'generalSalt' => SettingsPiwik::getSalt(),
            'dbuser'      => $dbConfig['username'],
            'dbpass'      => $dbConfig['password'],
        ];

        $mailConfig = Config::getInstance()->mail;

        if (!empty($mailConfig['username'])) {
            $valuesToReplace['smtpuser'] = $mailConfig['username'];
        }

        if (!empty($mailConfig['password'])) {
            $valuesToReplace['smtppass'] = $mailConfig['password'];
        }

        if (!empty($mailConfig['oauth_client_secret'])) {
            $valuesToReplace['smtpoauthclientsecret'] = $mailConfig['oauth_client_secret'];
        }

        if (!empty($mailConfig['oauth_private_key_password'])) {
            $valuesToReplace['smtpoauthprivatekeypassword'] = $mailConfig['oauth_private_key_password'];
        }

        return self::replaceValues($message, $valuesToReplace);
    }

    /**
     * @param array<string, mixed> $valuesToReplace
     */
    private static function replaceValues(string $message, array $valuesToReplace): string
    {
        // Remove possible empty entries
        $valuesToReplace = array_filter($valuesToReplace);

        // replace all sensitive values
        $message = str_replace(array_values($valuesToReplace), array_keys($valuesToReplace), $message);

        // remove the document root from all messages
        return str_replace(PIWIK_DOCUMENT_ROOT, '', $message);
    }

    /**
     * @param Exception|\Throwable $ex
     */
    private static function getErrorResponse($ex)
    {
        $debugTrace = self::redactForDebugOutput($ex->getTraceAsString());

        $message = $ex->getMessage();

        $isHtmlMessage = method_exists($ex, 'isHtmlMessage') && $ex->isHtmlMessage();

        if (!$isHtmlMessage && Request::isApiRequest(null)) {
            // covers the API error responses the module and action gate of the response builder
            // leaves out; an exception carrying an html message is served as an error page instead
            SecurityHeaders::sendForDataResponse();

            $outputFormat = strtolower(Common::getRequestVar('format', 'xml', 'string', $_GET + $_POST));
            $response = new ResponseBuilder($outputFormat);
            return $response->getResponseException($ex);
        } elseif (!$isHtmlMessage) {
            $message = Common::sanitizeInputValue(self::getMessageForResponse($ex));
        }


        $logoHeaderUrl = 'plugins/Morpheus/images/logo.svg';
        $logoFaviconUrl = 'plugins/CoreHome/images/favicon.png';
        try {
            $logo = new CustomLogo();
            if ($logo->hasSVGLogo()) {
                $logoHeaderUrl = $logo->getSVGLogoUrl();
            } else {
                $logoHeaderUrl = $logo->getHeaderLogoUrl();
            }
            $logoFaviconUrl = $logo->getPathUserFavicon();
        } catch (Exception $ex) {
            try {
                Log::debug($ex);
            } catch (\Exception $otherEx) {
                // DI container may not be setup at this point
            }
        }

        // Exceptions that should result in 4xx status code should not be logged
        $writeErrorLog = !($ex instanceof HttpCodeException && $ex->getCode() >= 400 && $ex->getCode() < 500);

        $redirectUrl = null;
        $countdownToRedirect = null;
        if ($ex instanceof IRedirectException) {
            $redirectUrl = $ex->getRedirectionUrl();
            $countdownToRedirect = $ex->getCountdown();
        }

        $hostname = Url::getRFCValidHostname();
        $hostStr = $hostname ? "[$hostname] " : '- ';

        $result = Piwik_GetErrorMessagePage(
            $message,
            $debugTrace,
            true,
            true,
            $logoHeaderUrl,
            $logoFaviconUrl,
            null,
            $hostStr,
            $writeErrorLog,
            $redirectUrl,
            $countdownToRedirect
        );

        try {
            /**
             * Triggered before a Piwik error page is displayed to the user.
             *
             * This event can be used to modify the content of the error page that is displayed when
             * an exception is caught.
             *
             * @param string &$result The HTML of the error page.
             * @param Exception $ex The Exception displayed in the error page.
             */
            Piwik::postEvent('FrontController.modifyErrorPage', [&$result, $ex]);
        } catch (ContainerDoesNotExistException $ex) {
            // this can happen when an error occurs before the Piwik environment is created
        }

        return $result;
    }

    public static function shouldPrintBackTraceWithMessage(): bool
    {
        if (
            class_exists('\Piwik\SettingsServer')
            && class_exists('\Piwik\Common')
            && \Piwik\SettingsServer::isArchivePhpTriggered()
            && \Piwik\Common::isPhpCliMode()
        ) {
            return true;
        }

        try {
            $isDevelopmentModeEnabled = Development::isEnabled();
        } catch (Exception $e) {
            $isDevelopmentModeEnabled = false;
        }

        return $isDevelopmentModeEnabled
            || (defined('PIWIK_PRINT_ERROR_BACKTRACE') && PIWIK_PRINT_ERROR_BACKTRACE)
            || !empty($GLOBALS['PIWIK_PRINT_ERROR_BACKTRACE'])
            || !empty($GLOBALS['PIWIK_TRACKER_DEBUG']);
    }

    private static function logException($exception, $loglevel = Log::ERROR)
    {
        try {
            switch ($loglevel) {
                case (Log::DEBUG):
                    StaticContainer::get(LoggerInterface::class)->debug('Uncaught exception: {exception}', [
                        'exception' => $exception,
                        'ignoreInScreenWriter' => true,
                    ]);
                    break;
                case (Log::ERROR):
                default:
                    StaticContainer::get(LoggerInterface::class)->error('Uncaught exception: {exception}', [
                        'exception' => $exception,
                        'ignoreInScreenWriter' => true,
                    ]);
            }
        } catch (DependencyException $ex) {
            // ignore (occurs if exception is thrown when resolving DI entries)
        } catch (ContainerDoesNotExistException $ex) {
            // ignore
        }
    }
}
