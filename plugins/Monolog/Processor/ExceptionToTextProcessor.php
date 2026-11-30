<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Monolog\Processor;

use Monolog\LogRecord;
use Piwik\Common;
use Piwik\Exception\InvalidRequestParameterException;
use Piwik\ExceptionHandler;
use Piwik\Log;
use Piwik\SettingsServer;
use Piwik\Url;

/**
 * Process a log record containing an exception to generate a textual message.
 */
class ExceptionToTextProcessor
{
    private bool $forcePrintBacktrace;

    public function __construct(bool $forcePrintBacktrace = false)
    {
        $this->forcePrintBacktrace = $forcePrintBacktrace;
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        if (!$this->contextContainsException($record)) {
            return $record;
        }

        /** @var \Throwable|array{message: string, file: string, line: int, ...} $exception */
        $exception = $record->context['exception'];

        if ($exception instanceof InvalidRequestParameterException) {
            return $record;
        }

        $exceptionStr = sprintf(
            "%s(%d): %s",
            ExceptionHandler::replaceValuesForOutput($exception instanceof \Throwable ? $exception->getFile() : $exception['file']),
            $exception instanceof \Throwable ? $exception->getLine() : $exception['line'],
            $this->getStackTrace($exception)
        );

        if (!str_contains($record->message, '{exception}')) {
            $message = $exceptionStr;
        } else {
            $message = str_replace('{exception}', $exceptionStr, ExceptionHandler::replaceValuesForOutput($record->message));
        }

        $message .= ' [' . $this->getErrorContext() . ']';

        return $record->with(message: $message);
    }

    private function contextContainsException(LogRecord $record): bool
    {
        return isset($record->context['exception'])
            && ($record->context['exception'] instanceof \Throwable
                || $this->isLooksLikeFatalErrorArray($record->context['exception']));
    }

    private function isLooksLikeFatalErrorArray(mixed $exception): bool
    {
        return is_array($exception) && isset($exception['message']) && isset($exception['file']) && isset($exception['line']);
    }

    /**
     * @param \Throwable|array{message: string, file: string, line: int, ...} $exception
     */
    private function getStackTrace(\Throwable|array $exception): string
    {
        if (Log::$debugBacktraceForTests) {
            return Log::$debugBacktraceForTests;
        }

        return self::formatMessageAndBacktrace(
            $exception,
            $this->forcePrintBacktrace || ExceptionHandler::shouldPrintBackTraceWithMessage(),
            // the log is shown in notifications and in the log viewer, so it is rewritten like a response
            true
        );
    }

    /**
     * @param \Throwable|array{message?: ?string, backtrace?: ?string, ...} $exception
     */
    public static function getMessageAndWholeBacktrace($exception, ?bool $shouldPrintBacktrace = null): string
    {
        if ($shouldPrintBacktrace === null) {
            $shouldPrintBacktrace = ExceptionHandler::shouldPrintBackTraceWithMessage();
        }

        return self::formatMessageAndBacktrace($exception, $shouldPrintBacktrace, false);
    }

    /**
     * @param \Throwable|array{message?: ?string, backtrace?: ?string, ...} $exception
     * @param bool $likeAResponse Whether the text is rewritten like the message of a response, or has the configured
     *                            credentials replaced.
     */
    private static function formatMessageAndBacktrace($exception, bool $shouldPrintBacktrace, bool $likeAResponse): string
    {
        $replaceValues = $likeAResponse
            ? ExceptionHandler::replaceValuesForOutput(...)
            : ExceptionHandler::replaceSensitiveValues(...);
        $getMessage = $likeAResponse
            ? ExceptionHandler::getMessageForResponse(...)
            : static fn (\Throwable $e): string => $replaceValues($e->getMessage());

        if (is_array($exception)) {
            $message = $replaceValues($exception['message'] ?? '');
            if ($shouldPrintBacktrace && isset($exception['backtrace'])) {
                $trace = $exception['backtrace'];
                $trace = $replaceValues($trace);
                return $message . "\n" . $trace;
            } else {
                return $message;
            }
        }

        if (!$shouldPrintBacktrace) {
            return $getMessage($exception);
        }

        $message = '';

        $e = $exception;
        do {
            if ($e !== $exception) {
                $message .= ",\ncaused by: ";
            }

            $message .= $getMessage($e);
            $message .= "\n" . $replaceValues($e->getTraceAsString());
        } while ($e = $e->getPrevious());

        return $message;
    }

    private function getErrorContext(): string
    {
        try {
            // the query of a tracking request holds visitor data
            $context = SettingsServer::isTrackerApiRequest() ? 'Tracking request' : 'Query: ' . Url::getCurrentQueryString();
            $context .= ', CLI mode: ' . (int)Common::isPhpCliMode();
            return $context;
        } catch (\Throwable $ex) {
            return 'cannot get url or cli mode: ' . ExceptionHandler::replaceValuesForOutput($ex->getMessage());
        }
    }
}
