<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Unit\Tracker;

use Piwik\Common;
use Piwik\Config;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tracker\Response;
use Piwik\Tests\Framework\Mock\Tracker;
use Exception;

class TestResponse extends Response
{
    protected function logExceptionToErrorLog($e)
    {
        // prevent console from outputting the error_log message
    }

    public function getMessageFromException($e)
    {
        return parent::getMessageFromException($e);
    }
}

/**
 * @group BulkTracking
 * @group ResponseTest
 * @group Plugins
 * @group Tracker
 */
class ResponseTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var TestResponse
     */
    private $response;

    public function setUp(): void
    {
        parent::setUp();
        Common::$headersSentInTests = [];
        $this->response = new TestResponse();
    }

    public function testOutputExceptionShouldAlwaysOutputApiResponseIfDebugModeIsDisabled()
    {
        $this->response->init($this->getTracker());
        $this->response->outputException($this->getTracker(), new Exception('My Custom Message'), 400);

        Fixture::checkResponse($this->response->getOutput());
    }

    /**
     * @dataProvider getStatusCodesAndErrorLogWrites
     */
    public function testOutputExceptionShouldWriteOnlyServerErrorsToPhpErrorLog(int $statusCode, bool $isWritten)
    {
        $response = new Response();
        $tracker = $this->getTracker();
        $response->init($tracker);

        $errorLog = $this->captureErrorLog(function () use ($response, $tracker, $statusCode): void {
            $response->outputException($tracker, new Exception('My Custom Message'), $statusCode);
        });
        $response->getOutput();

        if ($isWritten) {
            $this->assertStringContainsString('Error in Matomo (tracker): My Custom Message', $errorLog);
        } else {
            $this->assertSame('', $errorLog);
        }
    }

    public function testOutputExceptionShouldMaskSensitiveValuesInPhpErrorLog()
    {
        $previousPassword = Config::getInstance()->database['password'];
        Config::getInstance()->database['password'] = 'mySecretDbPassword';

        $response = new Response();
        $tracker = $this->getTracker();
        $response->init($tracker);

        try {
            $errorLog = $this->captureErrorLog(function () use ($response, $tracker): void {
                $response->outputException($tracker, new Exception('Failed with mySecretDbPassword'), 500);
            });
        } finally {
            Config::getInstance()->database['password'] = $previousPassword;
        }
        $response->getOutput();

        $this->assertStringContainsString('Failed with dbpass', $errorLog);
        $this->assertStringNotContainsString('mySecretDbPassword', $errorLog);
    }

    public function getStatusCodesAndErrorLogWrites(): iterable
    {
        yield 'bad request' => [400, false];
        yield 'unauthorized' => [401, false];
        yield 'forbidden' => [403, false];
        yield 'server error' => [500, true];
        yield 'service unavailable' => [503, true];
    }

    public function testOutputExceptionShouldOutputDebugMessageIfEnabled()
    {
        $tracker = $this->getTracker();
        $this->response->init($tracker);

        $tracker->enableDebugMode();

        $this->response->outputException($tracker, new Exception('My Custom Message'), 400);

        $content = $this->response->getOutput();

        self::assertStringContainsString('An exception occurred', $content);
        self::assertStringContainsString('My Custom Message', $content);
    }

    public function testOutputResponseShouldOutputStandardApiResponse()
    {
        $this->response->init($this->getTracker());
        $this->response->outputResponse($this->getTracker());

        Fixture::checkResponse($this->response->getOutput());
    }

    public function testOutputResponseShouldNotOutputApiResponseIfDebugModeIsEnabledAsWePrintOtherStuff()
    {
        $this->response->init($this->getTracker());

        $tracker = $this->getTracker();
        $tracker->enableDebugMode();
        $this->response->outputResponse($tracker);

        $this->assertEquals('', $this->response->getOutput());
    }

    public function testOutputResponseShouldNotOutputApiResponseIfSomethingWasPrintedUpfront()
    {
        $this->response->init($this->getTracker());

        echo 5;
        $this->response->outputResponse($this->getTracker());

        $this->assertEquals('5', $this->response->getOutput());
    }

    public function testOutputResponseShouldNotOutputResponseTwiceIfExceptionWasAlreadyOutput()
    {
        $this->response->init($this->getTracker());

        $this->response->outputException($this->getTracker(), new Exception('My Custom Message'), 400);
        $this->response->outputResponse($this->getTracker());

        Fixture::checkResponse($this->response->getOutput());
    }

    public function testOutputResponseShouldKeepExceptionResponseIfNothingWasTracked()
    {
        $tracker = $this->getTracker();
        $tracker->setCountOfLoggedRequests(0);
        $this->response->init($tracker);

        $_GET['idsite'] = '1';
        $this->response->outputException($tracker, new Exception('My Custom Message'), 500);
        $this->response->outputResponse($tracker);
        unset($_GET['idsite']);

        Fixture::checkResponse($this->response->getOutput());
        $this->assertSame(['HTTP/1.1 500 Internal Server Error'], $this->getSentStatusLines());
    }

    public function testOutputExceptionShouldKeepStatusCodeIfNoImageIsRequested()
    {
        $tracker = $this->getTracker();
        $tracker->setCountOfLoggedRequests(0);
        $this->response->init($tracker);

        $_GET['send_image'] = '0';
        $this->response->outputException($tracker, new Exception('My Custom Message'), 400);
        $this->response->outputResponse($tracker);
        unset($_GET['send_image']);

        $this->assertEquals('', $this->response->getOutput());
        $this->assertSame(['HTTP/1.1 400 Bad Request'], $this->getSentStatusLines());
    }

    public function testOutputExceptionShouldNotKeepStatusCodeIfRequestWasAlreadyTracked()
    {
        $tracker = $this->getTracker();
        $this->response->init($tracker);

        $_GET['send_image'] = '0';
        $this->response->outputException($tracker, new Exception('My Custom Message'), 500);
        $this->response->outputResponse($tracker);
        unset($_GET['send_image']);

        $this->assertEquals('', $this->response->getOutput());
        $this->assertSame(['HTTP/1.1 204 No Response'], $this->getSentStatusLines());
    }

    public function testOutputExceptionShouldNotSendErrorCodeWithImageIfRequestWasAlreadyTracked()
    {
        $tracker = $this->getTracker();
        $this->response->init($tracker);

        $this->response->outputException($tracker, new Exception('My Custom Message'), 500);
        $this->response->outputResponse($tracker);

        Fixture::checkResponse($this->response->getOutput());
        $this->assertSame([], $this->getSentStatusLines());
    }

    public function testOutputResponseShouldOutputNoResponseIf204HeaderIsRequested()
    {
        $this->response->init($this->getTracker());

        $_GET['send_image'] = '0';
        $this->response->outputResponse($this->getTracker());
        unset($_GET['send_image']);

        $this->assertEquals('', $this->response->getOutput());
    }

    public function testOutputResponseShouldOutputPiwikMessageInCaseNothingWasTracked()
    {
        $this->response->init($this->getTracker());

        $tracker = $this->getTracker();
        $tracker->setCountOfLoggedRequests(0);
        $this->response->outputResponse($tracker);

        $this->assertEquals(
            "This resource is part of Matomo. Keep full control of your data with the leading free and open source <a href='https://matomo.org' target='_blank' rel='noopener noreferrer nofollow'>web analytics & conversion optimisation platform</a>.<br>\nThis file is the endpoint for the Matomo tracking API. If you want to access the Matomo UI or use the Reporting API, please use <a href='index.php'>index.php</a> instead.\n",
            $this->response->getOutput()
        );
    }

    public function testGetMessageFromExceptionShouldNotOutputAnyDetailsIfErrorContainsDbCredentials()
    {
        $message = $this->response->getMessageFromException(new Exception('Test Message', 1044));
        $this->assertStringStartsWith("Error while connecting to the Matomo database", $message);

        $message = $this->response->getMessageFromException(new Exception('Test Message', 42000));
        $this->assertStringStartsWith("Error while connecting to the Matomo database", $message);
    }

    public function testGetMessageFromExceptionShouldReturnMessageAndTraceInCaseIsCli()
    {
        $message = $this->response->getMessageFromException(new Exception('Test Message', 8150));
        $this->assertStringStartsWith("Test Message\n#0 ", $message);
    }

    public function testGetMessageFromExceptionShouldOnlyReturnMessageInCaseIsNotCli()
    {
        Common::$isCliMode = false;
        $message = $this->response->getMessageFromException(new Exception('Test Message', 8150));
        Common::$isCliMode = true;

        $this->assertStringStartsWith("Test Message", $message);
    }

    public function testOutputResponseShouldOutputApiResponseIfTrackerIsDisabled()
    {
        $this->response->init($this->getTracker());

        $tracker = $this->getTracker();
        $tracker->setCountOfLoggedRequests(0);
        $tracker->disableShouldRecordStatistics();
        $this->response->outputResponse($tracker);

        Fixture::checkResponse($this->response->getOutput());
        $this->assertSame(['HTTP/1.1 503 Service Unavailable'], $this->getSentStatusLines());
    }

    public function testOutputResponseShouldKeep503IfTrackerIsDisabledAndNoImageIsRequested()
    {
        $tracker = $this->getTracker();
        $tracker->setCountOfLoggedRequests(0);
        $tracker->disableShouldRecordStatistics();
        $this->response->init($tracker);

        $_GET['send_image'] = '0';
        $this->response->outputResponse($tracker);
        unset($_GET['send_image']);

        $this->assertEquals('', $this->response->getOutput());
        $this->assertSame(['HTTP/1.1 503 Service Unavailable'], $this->getSentStatusLines());
    }

    public function testOutputResponseShouldOuputCustomImageIfCustomBase64ImageSet()
    {
        // Base64 sample image string (4x4px red PNG made in GIMP)
        $base64Image = 'iVBORw0KGgoAAAANSUhEUgAAAAUAAAAFCAIAAAACDbGyAAAACXBIWXMAAC4jAAAuIwF4pT92AAAAB3RJTUUH5QgLFiABlwQnpwAAABl0RVh0Q29tbWVudABDcmVhdGVkIHdpdGggR0lNUFeBDhcAAAAUSURBVAjXY/wjLMyABJgYUAGpfABbJQEsALGyNgAAAABJRU5ErkJggg==';

        // Initialise the custom_image setting
        $config = Config::getInstance();
        $trackerSettings = $config->Tracker;
        $trackerSettings['custom_image'] = $base64Image;
        $config->Tracker = $trackerSettings;

        // Get the response
        $tracker = $this->getTracker();
        $this->response->init($tracker);
        $this->response->outputResponse($tracker);
        $response = $this->response->getOutput();

        // Encode the response back into base64 and compare with the original
        $this->assertSame($base64Image, base64_encode($response));
    }

    public function testOutputResponseShouldOuputCustomImageIfCustomImageFileSet()
    {

        // Using the Matomo logo file from the Morpheus theme plugin
        $testImagePath = PIWIK_INCLUDE_PATH . '/plugins/Morpheus/images/logo.png';
        $this->assertFileExists($testImagePath, "Unable to find the test image for custom image file test");
        $md5File = md5_file($testImagePath);

        // Initialise the custom_image setting
        $config = Config::getInstance();
        $trackerSettings = $config->Tracker;
        $trackerSettings['custom_image'] = $testImagePath;
        $config->Tracker = $trackerSettings;

        // Get the response
        $tracker = $this->getTracker();
        $this->response->init($tracker);
        $this->response->outputResponse($tracker);
        $response = $this->response->getOutput();
        $md5Response = md5($response);

        // Compare the hash of the response with the file hash
        $this->assertSame($md5Response, $md5File);
    }

    private function captureErrorLog(callable $callback): string
    {
        $errorLogFile = tempnam(sys_get_temp_dir(), 'tracker_error_log');
        $previousErrorLog = ini_set('error_log', $errorLogFile);

        try {
            $callback();

            return (string) file_get_contents($errorLogFile);
        } finally {
            ini_set('error_log', (string) $previousErrorLog);
            unlink($errorLogFile);
        }
    }

    private function getSentStatusLines(): array
    {
        return array_values(array_filter(array_keys(Common::$headersSentInTests), function ($header) {
            return str_starts_with($header, 'HTTP/');
        }));
    }

    private function getTracker()
    {
        $tracker = new Tracker();
        $tracker->setCountOfLoggedRequests(5);
        return $tracker;
    }
}
