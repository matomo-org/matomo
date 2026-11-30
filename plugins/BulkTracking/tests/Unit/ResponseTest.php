<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\BulkTracking\tests\Unit;

use Piwik\Common;
use Piwik\Plugins\BulkTracking\Tracker\Response;
use Piwik\Tests\Framework\Mock\Tracker;
use Piwik\Tests\Framework\TestCase\UnitTestCase;
use Exception;

/**
 * @group BulkTracking
 * @group ResponseTest
 * @group Plugins
 */
class ResponseTest extends UnitTestCase
{
    /**
     * @var Response
     */
    private $response;

    public function setUp(): void
    {
        parent::setUp();

        Common::$headersSentInTests = [];
        $mock = self::getMockBuilder(Response::class)->onlyMethods(['logExceptionToErrorLog']);
        $this->response = $mock->getMock();
        $this->response->init(new Tracker());
    }

    public function testOutputExceptionShouldOutputBulkResponse()
    {
        $tracker = $this->getTrackerWithCountedRequests();

        $this->response->outputException($tracker, new Exception('My Custom Message'), 400);
        $content = $this->response->getOutput();

        $this->assertEquals('{"status":"error","tracked":5,"invalid":0}', $content);
    }

    /**
     * @dataProvider getStatusCodesAndErrorLogWrites
     */
    public function testOutputExceptionShouldWriteOnlyServerErrorsToPhpErrorLog(int $statusCode, bool $isWritten)
    {
        // the output goes to the buffer setUp() started
        $response = new Response();

        $errorLogFile = tempnam(sys_get_temp_dir(), 'tracker_error_log');
        $previousErrorLog = ini_set('error_log', $errorLogFile);
        try {
            $response->outputException($this->getTrackerWithCountedRequests(), new Exception('My Custom Message'), $statusCode);
            $errorLog = (string) file_get_contents($errorLogFile);
        } finally {
            ini_set('error_log', (string) $previousErrorLog);
            unlink($errorLogFile);
        }
        $response->getOutput();

        if ($isWritten) {
            $this->assertStringContainsString('Error in Matomo (tracker): My Custom Message', $errorLog);
        } else {
            $this->assertSame('', $errorLog);
        }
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
        $tracker = $this->getTrackerWithCountedRequests();
        $tracker->enableDebugMode();

        $this->response->outputException($tracker, new Exception('My Custom Message'), 400);
        $content = $this->response->getOutput();

        $this->assertStringStartsWith('{"status":"error","tracked":5,"invalid":0,"message":"My Custom Message\n', $content);
    }

    public function testOutputResponseShouldOutputBulkResponse()
    {
        $tracker = $this->getTrackerWithCountedRequests();

        $this->response->outputResponse($tracker);
        $content = $this->response->getOutput();

        $this->assertEquals('{"status":"success","tracked":5,"invalid":0}', $content);
    }

    public function testOutputResponseShouldAnswer503IfTrackerIsDisabled()
    {
        $tracker = new Tracker();
        $tracker->disableShouldRecordStatistics();

        $this->response->outputResponse($tracker);

        $this->assertEquals('{"status":"error","tracked":0,"invalid":0}', $this->response->getOutput());
        $this->assertSame(['HTTP/1.1 503 Service Unavailable'], $this->getSentStatusLines());
    }

    public function testOutputResponseShouldAnswer503WithoutBodyIfTrackerIsDisabledAndNoResponseIsRequested()
    {
        $tracker = new Tracker();
        $tracker->disableShouldRecordStatistics();
        $this->response->setShouldSendResponse(false);

        $this->response->outputResponse($tracker);

        $this->assertEquals('', $this->response->getOutput());
        $this->assertSame(['HTTP/1.1 503 Service Unavailable'], $this->getSentStatusLines());
    }

    public function testOutputResponseShouldAnswer503IfTrackerIsDisabledAndDebugOutputWasPrinted()
    {
        $tracker = new Tracker();
        $tracker->disableShouldRecordStatistics();

        echo 'debug output';
        $this->response->outputResponse($tracker);

        $this->assertEquals('debug output', $this->response->getOutput());
        $this->assertSame(['HTTP/1.1 503 Service Unavailable'], $this->getSentStatusLines());
    }

    public function testOutputResponseShouldKeepTheExceptionResponseIfTrackerIsDisabled()
    {
        $tracker = new Tracker();
        $tracker->disableShouldRecordStatistics();

        $this->response->outputException($tracker, new Exception('My Custom Message'), 500);
        $this->response->outputResponse($tracker);

        $this->assertEquals('{"status":"error","tracked":0,"invalid":0}', $this->response->getOutput());
        $this->assertSame(['HTTP/1.1 500 Internal Server Error'], $this->getSentStatusLines());
    }

    public function testOutputResponseShouldNotOutputAnythingIfExceptionResponseAlreadySent()
    {
        $tracker = $this->getTrackerWithCountedRequests();

        $this->response->outputException($tracker, new Exception('My Custom Message'), 400);
        $this->response->outputResponse($tracker);
        $content = $this->response->getOutput();

        $this->assertEquals('{"status":"error","tracked":5,"invalid":0}', $content);
    }

    public function testOutputResponseShouldIncludeInvalidIndicesIfExceptionSetAndRequestAuthenticated()
    {
        $tracker = $this->getTrackerWithCountedRequests();

        $this->response->setInvalidRequests(array(10, 20));
        $this->response->setIsAuthenticated(true);
        $this->response->outputException($tracker, new Exception('My Custom Message'), 400);
        $content = $this->response->getOutput();

        $this->assertEquals('{"status":"error","tracked":5,"invalid":2,"invalid_indices":[10,20]}', $content);
    }

    public function testOutputResponseShouldOutputInvalidRequestsIfInvalidIndicesSetAndRequestNotAuthenticated()
    {
        $tracker = $this->getTrackerWithCountedRequests();

        $this->response->setInvalidRequests(array(5, 63, 72));
        $this->response->outputResponse($tracker);
        $content = $this->response->getOutput();

        $this->assertEquals('{"status":"success","tracked":5,"invalid":3}', $content);
    }

    public function testOutputResponseShouldOutputInvalidRequestsIfInvalidIndicesSetAndRequestAuthenticated()
    {
        $tracker = $this->getTrackerWithCountedRequests();

        $this->response->setInvalidRequests(array(5, 63, 72));
        $this->response->setIsAuthenticated(true);
        $this->response->outputResponse($tracker);
        $content = $this->response->getOutput();

        $this->assertEquals('{"status":"success","tracked":5,"invalid":3,"invalid_indices":[5,63,72]}', $content);
    }

    /**
     * @return string[]
     */
    private function getSentStatusLines(): array
    {
        return array_values(array_filter(array_keys(Common::$headersSentInTests), function ($header) {
            return str_starts_with($header, 'HTTP/');
        }));
    }

    private function getTrackerWithCountedRequests()
    {
        $tracker = new Tracker();
        $tracker->setCountOfLoggedRequests(5);
        return $tracker;
    }
}
