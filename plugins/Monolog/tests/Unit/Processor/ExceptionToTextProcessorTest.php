<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Monolog\tests\Unit\Processor;

use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Runner\Version;
use Piwik\Access;
use Piwik\Common;
use Piwik\Config;
use Piwik\Log;
use Piwik\Piwik;
use Piwik\Plugins\Monolog\Processor\ExceptionToTextProcessor;
use Piwik\SettingsServer;

/**
 * @group Log
 * @covers \Piwik\Plugins\Monolog\Processor\ExceptionToTextProcessor
 */
class ExceptionToTextProcessorTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var bool
     */
    private $hasSuperUserAccess;

    protected function setUp(): void
    {
        parent::setUp();

        Common::$isCliMode = true;
        $this->hasSuperUserAccess = Access::getInstance()->hasSuperUserAccess();
        Access::getInstance()->setSuperUserAccess(true);
    }

    protected function tearDown(): void
    {
        Access::getInstance()->setSuperUserAccess($this->hasSuperUserAccess);
        parent::tearDown();
    }

    public function testItShouldSkipIfNoException()
    {
        $processor = new ExceptionToTextProcessor();

        $record = new LogRecord(
            new DateTimeImmutable(),
            'logger',
            Level::Debug,
            'Hello world',
            array(),
            array()
        );

        $this->assertEquals($record, $processor($record));
    }

    public function testItShouldReplaceMessageWithFormattedException()
    {
        $processor = new ExceptionToTextProcessor();
        Log::$debugBacktraceForTests = '[message and stack trace]';

        $exception = new \Exception('Hello world');
        $record = new LogRecord(
            new DateTimeImmutable(),
            'logger',
            Level::Debug,
            '',
            array(
                'exception' => $exception,
            ),
            array()
        );

        $result = $processor($record);

        $expected = array(
            'message' => str_replace(PIWIK_INCLUDE_PATH, '', __FILE__) . "(%d): [message and stack trace] [Query: , CLI mode: 1]",
            'context' => array(
                'exception' => $exception,
            ),
        );

        $this->assertStringMatchesFormat($expected['message'], $result['message']);
        $this->assertEquals($expected['context'], $result['context']);
    }

    public function testItShouldNotAddTheQueryOfATrackingRequest()
    {
        $processor = new ExceptionToTextProcessor();
        Log::$debugBacktraceForTests = '[message and stack trace]';
        $_SERVER['QUERY_STRING'] = 'idsite=1&url=https%3A%2F%2Fexample.org%2Fprivate';
        SettingsServer::setIsTrackerApiRequest();

        try {
            $result = $processor(new LogRecord(
                new DateTimeImmutable(),
                'logger',
                Level::Error,
                'Exception: {exception}',
                ['exception' => new \Exception('Hello world')],
                []
            ));
        } finally {
            SettingsServer::setIsNotTrackerApiRequest();
            unset($_SERVER['QUERY_STRING']);
        }

        $this->assertStringEndsWith('[message and stack trace] [Tracking request, CLI mode: 1]', $result['message']);
        $this->assertStringNotContainsString('example.org', $result['message']);
    }

    public function testItShouldFormatPhpErrorsLikeExceptions()
    {
        $processor = new ExceptionToTextProcessor();
        Log::$debugBacktraceForTests = '[message and stack trace]';

        $error = new \TypeError('Hello world');
        $record = new LogRecord(
            new DateTimeImmutable(),
            'logger',
            Level::Error,
            'Uncaught exception: {exception}',
            ['exception' => $error],
            []
        );

        $result = $processor($record);

        $this->assertStringMatchesFormat(
            'Uncaught exception: ' . str_replace(PIWIK_INCLUDE_PATH, '', __FILE__) . '(%d): [message and stack trace] [Query: , CLI mode: 1]',
            $result['message']
        );
        $this->assertSame(['exception' => $error], $result['context']);
    }

    public function testItShouldNotLookForTheConfiguredCredentials()
    {
        $processor = new ExceptionToTextProcessor();
        Log::$debugBacktraceForTests = '';

        $database = Config::getInstance()->database;
        Config::getInstance()->database['username'] = 'myTestDbUser';
        Config::getInstance()->database['password'] = 'myTestDbPass';

        try {
            $result = $processor(new LogRecord(
                new DateTimeImmutable(),
                'logger',
                Level::Warning,
                'Failed for myTestDbUser: {exception}',
                ['exception' => new \TypeError('Value myTestDbPass given')],
                []
            ));
        } finally {
            Config::getInstance()->database = $database;
        }

        // a log entry shown in a notification must not tell whether a value in it is a configured credential
        $this->assertStringContainsString('Failed for myTestDbUser: ', $result['message']);
        $this->assertStringContainsString('Value myTestDbPass given', $result['message']);
    }

    public function testItShouldRewriteTheDatabaseAccount()
    {
        $processor = new ExceptionToTextProcessor();
        Log::$debugBacktraceForTests = '';

        $result = $processor(new LogRecord(
            new DateTimeImmutable(),
            'logger',
            Level::Error,
            'Uncaught exception: {exception}',
            ['exception' => new \PDOException("SQLSTATE[HY000] [1045] Access denied for user 'some'@'localhost' (using password: YES)")],
            []
        ));

        $this->assertStringContainsString("Access denied for user 'dbuser'@'localhost'", $result['message']);
        $this->assertStringNotContainsString("'some'", $result['message']);
    }

    public function testItShouldHideTheLimitErrorsOfTheDatabaseAccount()
    {
        $processor = new ExceptionToTextProcessor();
        Log::$debugBacktraceForTests = '';

        $message = "SQLSTATE[42000]: Syntax error or access violation: 1226 User 'some' has exceeded the 'max_questions' resource (current value: 5)";
        $result = $processor(new LogRecord(
            new DateTimeImmutable(),
            'logger',
            Level::Error,
            'Uncaught exception: {exception}',
            ['exception' => new \Zend_Db_Statement_Exception($message, 42000)],
            []
        ));

        $this->assertStringContainsString(Piwik::translate('General_ExceptionDatabaseResourceLimit'), $result['message']);
        $this->assertStringNotContainsString("'some'", $result['message']);
    }

    public function testItShouldNotLookForTheConfiguredCredentialsInTheBacktrace()
    {
        $processor = new ExceptionToTextProcessor(true);
        Log::$debugBacktraceForTests = '';

        $database = Config::getInstance()->database;
        Config::getInstance()->database['password'] = 'myTestDbPass';

        try {
            $result = $processor(new LogRecord(
                new DateTimeImmutable(),
                'logger',
                Level::Error,
                '{exception}',
                ['exception' => new \Exception('Value myTestDbPass given', 0, new \Exception('caused by myTestDbPass'))],
                []
            ));
        } finally {
            Config::getInstance()->database = $database;
        }

        $this->assertStringContainsString("Value myTestDbPass given\n#0 ", $result['message']);
        $this->assertStringContainsString("caused by: caused by myTestDbPass\n#0 ", $result['message']);
    }

    public function testGetMessageAndWholeBacktraceStillReplacesTheConfiguredCredentials()
    {
        $database = Config::getInstance()->database;
        Config::getInstance()->database['password'] = 'myTestDbPass';

        try {
            $message = ExceptionToTextProcessor::getMessageAndWholeBacktrace(new \Exception('Value myTestDbPass given'), false);
        } finally {
            Config::getInstance()->database = $database;
        }

        $this->assertSame('Value dbpass given', $message);
    }

    public function testItShouldAddSeverityForErrors()
    {
        $processor = new ExceptionToTextProcessor();
        Log::$debugBacktraceForTests = '[message and stack trace]';

        $exception = new \ErrorException('Hello world', 0, 1, 'file.php', 123);
        $record = new LogRecord(
            new DateTimeImmutable(),
            'logger',
            Level::Debug,
            '',
            array(
                'exception' => $exception,
            ),
            array()
        );

        $result = $processor($record);

        $expected = array(
            'message' => "file.php(123): [message and stack trace] [Query: , CLI mode: 1]",
            'context' => array(
                'exception' => $exception,
            ),
        );

        $this->assertEquals($expected['message'], $result['message']);
        $this->assertEquals($expected['context'], $result['context']);
    }

    public function testGetMessageAndWholeBacktraceDoesNotPrintBacktraceIfInCliModeAndNotCoreArchive()
    {
        $ex = new \Exception('test message');

        Common::$isCliMode = true;
        unset($_GET['trigger']);

        $wholeTrace = ExceptionToTextProcessor::getMessageAndWholeBacktrace($ex);

        $expected = <<<EOI
test message
EOI;

        $this->assertEquals($expected, $wholeTrace);
    }

    public function testGetMessageAndWholeBacktraceDoesNotPrintBacktraceIfNotInCliModeAndInCoreArchive()
    {
        $ex = new \Exception('test message');

        Common::$isCliMode = false;
        $_GET['trigger'] = 'archivephp';

        $wholeTrace = ExceptionToTextProcessor::getMessageAndWholeBacktrace($ex);

        $expected = <<<EOI
test message
EOI;

        $this->assertEquals($expected, $wholeTrace);
    }

    public function testGetMessageAndWholeBacktracePrintsBacktraceIfInCliModeAndInCoreArchiveEvenIfGlobalVarIsNotSet()
    {
        $ex = new \Exception('test message');

        Common::$isCliMode = true;
        $_GET['trigger'] = 'archivephp';

        $wholeTrace = ExceptionToTextProcessor::getMessageAndWholeBacktrace($ex);
        $wholeTrace = preg_replace('/\\(\\d+\\)/', '', $wholeTrace);
        $wholeTrace = str_replace(PIWIK_INCLUDE_PATH, '', $wholeTrace);

        $expected = <<<EOI
test message
#0 /vendor/phpunit/phpunit/src/Framework/TestCase.php: Piwik\\Plugins\\Monolog\\tests\\Unit\\Processor\\ExceptionToTextProcessorTest->testGetMessageAndWholeBacktracePrintsBacktraceIfInCliModeAndInCoreArchiveEvenIfGlobalVarIsNotSet()
#1 /vendor/phpunit/phpunit/src/Framework/TestCase.php: PHPUnit\\Framework\\TestCase->runTest()
#2 /vendor/phpunit/phpunit/src/Framework/TestResult.php: PHPUnit\\Framework\\TestCase->runBare()
#3 /vendor/phpunit/phpunit/src/Framework/TestCase.php: PHPUnit\\Framework\\TestResult->run(Object(Piwik\\Plugins\\Monolog\\tests\\Unit\\Processor\\ExceptionToTextProcessorTest))
#4 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestCase->run(Object(PHPUnit\\Framework\\TestResult))
#5 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#6 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#7 /vendor/phpunit/phpunit/src/TextUI/TestRunner.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#8 /vendor/phpunit/phpunit/src/TextUI/Command.php: PHPUnit\\TextUI\\TestRunner->doRun(Object(PHPUnit\\Framework\\TestSuite), Array, Array, true)
#9 /vendor/phpunit/phpunit/src/TextUI/Command.php: PHPUnit\\TextUI\\Command->run(Array, true)
#10 /vendor/phpunit/phpunit/phpunit: PHPUnit\\TextUI\\Command::main()
#11 {main}
EOI;

        $this->assertEquals($this->handleNewerPHPUnitTrace($expected), $wholeTrace);
    }

    public function testGetMessageAndWholeBacktracePrintsBacktraceIfPIWIKPRINTERRORBACKTRACEIsDefined()
    {
        $ex = new \Exception('test message');

        $GLOBALS['PIWIK_PRINT_ERROR_BACKTRACE'] = 1;

        $wholeTrace = ExceptionToTextProcessor::getMessageAndWholeBacktrace($ex);
        $wholeTrace = preg_replace('/\\(\\d+\\)/', '', $wholeTrace);
        $wholeTrace = str_replace(PIWIK_INCLUDE_PATH, '', $wholeTrace);

        $expected = <<<EOI
test message
#0 /vendor/phpunit/phpunit/src/Framework/TestCase.php: Piwik\\Plugins\\Monolog\\tests\\Unit\\Processor\\ExceptionToTextProcessorTest->testGetMessageAndWholeBacktracePrintsBacktraceIfPIWIKPRINTERRORBACKTRACEIsDefined()
#1 /vendor/phpunit/phpunit/src/Framework/TestCase.php: PHPUnit\\Framework\\TestCase->runTest()
#2 /vendor/phpunit/phpunit/src/Framework/TestResult.php: PHPUnit\\Framework\\TestCase->runBare()
#3 /vendor/phpunit/phpunit/src/Framework/TestCase.php: PHPUnit\\Framework\\TestResult->run(Object(Piwik\\Plugins\\Monolog\\tests\\Unit\\Processor\\ExceptionToTextProcessorTest))
#4 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestCase->run(Object(PHPUnit\\Framework\\TestResult))
#5 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#6 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#7 /vendor/phpunit/phpunit/src/TextUI/TestRunner.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#8 /vendor/phpunit/phpunit/src/TextUI/Command.php: PHPUnit\\TextUI\\TestRunner->doRun(Object(PHPUnit\\Framework\\TestSuite), Array, Array, true)
#9 /vendor/phpunit/phpunit/src/TextUI/Command.php: PHPUnit\\TextUI\\Command->run(Array, true)
#10 /vendor/phpunit/phpunit/phpunit: PHPUnit\\TextUI\\Command::main()
#11 {main}
EOI;

        $this->assertEquals($this->handleNewerPHPUnitTrace($expected), $wholeTrace);
    }

    public function testGetMessageAndWholeBacktracePrintsBacktraceIfPIWIKTRACKERDEBUGGlobalIsSet()
    {
        $ex = new \Exception('test message');

        $GLOBALS['PIWIK_TRACKER_DEBUG'] = 1;

        $wholeTrace = ExceptionToTextProcessor::getMessageAndWholeBacktrace($ex);
        $wholeTrace = preg_replace('/\\(\\d+\\)/', '', $wholeTrace);
        $wholeTrace = str_replace(PIWIK_INCLUDE_PATH, '', $wholeTrace);

        $expected = <<<EOI
test message
#0 /vendor/phpunit/phpunit/src/Framework/TestCase.php: Piwik\\Plugins\\Monolog\\tests\\Unit\\Processor\\ExceptionToTextProcessorTest->testGetMessageAndWholeBacktracePrintsBacktraceIfPIWIKTRACKERDEBUGGlobalIsSet()
#1 /vendor/phpunit/phpunit/src/Framework/TestCase.php: PHPUnit\\Framework\\TestCase->runTest()
#2 /vendor/phpunit/phpunit/src/Framework/TestResult.php: PHPUnit\\Framework\\TestCase->runBare()
#3 /vendor/phpunit/phpunit/src/Framework/TestCase.php: PHPUnit\\Framework\\TestResult->run(Object(Piwik\\Plugins\\Monolog\\tests\\Unit\\Processor\\ExceptionToTextProcessorTest))
#4 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestCase->run(Object(PHPUnit\\Framework\\TestResult))
#5 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#6 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#7 /vendor/phpunit/phpunit/src/TextUI/TestRunner.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#8 /vendor/phpunit/phpunit/src/TextUI/Command.php: PHPUnit\\TextUI\\TestRunner->doRun(Object(PHPUnit\\Framework\\TestSuite), Array, Array, true)
#9 /vendor/phpunit/phpunit/src/TextUI/Command.php: PHPUnit\\TextUI\\Command->run(Array, true)
#10 /vendor/phpunit/phpunit/phpunit: PHPUnit\\TextUI\\Command::main()
#11 {main}
EOI;

        $this->assertEquals($this->handleNewerPHPUnitTrace($expected), $wholeTrace);
    }

    public function testGetMessageAndWholeBacktraceHandlesArrayInputWhenBacktraceIsEnabled()
    {
        $GLOBALS['PIWIK_PRINT_ERROR_BACKTRACE'] = 1;

        $exArray = [
            'message' => 'themessage',
            'backtrace' => 'thestacktrace',
        ];

        $wholeTrace = ExceptionToTextProcessor::getMessageAndWholeBacktrace($exArray);

        $expected = <<<EOI
themessage
thestacktrace
EOI;

        $this->assertEquals($expected, $wholeTrace);
    }

    public function testGetMessageAndWholeBacktraceHandlesArrayInputWhenBacktraceIsDisabled()
    {
        $exArray = [
            'message' => 'themessage',
            'backtrace' => 'thestacktrace',
        ];

        $wholeTrace = ExceptionToTextProcessor::getMessageAndWholeBacktrace($exArray);

        $expected = 'themessage';

        $this->assertEquals($expected, $wholeTrace);
    }

    public function testGetMessageAndWholeBacktraceShouldCombineCausedByExceptionBacktraces()
    {
        $ex1 = new \Exception('caused by 2');
        $ex2 = new \Exception('caused by 1', 0, $ex1);
        $ex3 = new \Exception('test message', 0, $ex2);

        $GLOBALS['PIWIK_TRACKER_DEBUG'] = 1;

        $wholeTrace = ExceptionToTextProcessor::getMessageAndWholeBacktrace($ex3);
        $wholeTrace = preg_replace('/\\(\\d+\\)/', '', $wholeTrace);
        $wholeTrace = str_replace(PIWIK_INCLUDE_PATH, '', $wholeTrace);

        $expected = <<<EOI
test message
#0 /vendor/phpunit/phpunit/src/Framework/TestCase.php: Piwik\\Plugins\\Monolog\\tests\\Unit\\Processor\\ExceptionToTextProcessorTest->testGetMessageAndWholeBacktraceShouldCombineCausedByExceptionBacktraces()
#1 /vendor/phpunit/phpunit/src/Framework/TestCase.php: PHPUnit\\Framework\\TestCase->runTest()
#2 /vendor/phpunit/phpunit/src/Framework/TestResult.php: PHPUnit\\Framework\\TestCase->runBare()
#3 /vendor/phpunit/phpunit/src/Framework/TestCase.php: PHPUnit\\Framework\\TestResult->run(Object(Piwik\\Plugins\\Monolog\\tests\\Unit\\Processor\\ExceptionToTextProcessorTest))
#4 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestCase->run(Object(PHPUnit\\Framework\\TestResult))
#5 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#6 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#7 /vendor/phpunit/phpunit/src/TextUI/TestRunner.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#8 /vendor/phpunit/phpunit/src/TextUI/Command.php: PHPUnit\\TextUI\\TestRunner->doRun(Object(PHPUnit\\Framework\\TestSuite), Array, Array, true)
#9 /vendor/phpunit/phpunit/src/TextUI/Command.php: PHPUnit\\TextUI\\Command->run(Array, true)
#10 /vendor/phpunit/phpunit/phpunit: PHPUnit\\TextUI\\Command::main()
#11 {main},
caused by: caused by 1
#0 /vendor/phpunit/phpunit/src/Framework/TestCase.php: Piwik\\Plugins\\Monolog\\tests\\Unit\\Processor\\ExceptionToTextProcessorTest->testGetMessageAndWholeBacktraceShouldCombineCausedByExceptionBacktraces()
#1 /vendor/phpunit/phpunit/src/Framework/TestCase.php: PHPUnit\\Framework\\TestCase->runTest()
#2 /vendor/phpunit/phpunit/src/Framework/TestResult.php: PHPUnit\\Framework\\TestCase->runBare()
#3 /vendor/phpunit/phpunit/src/Framework/TestCase.php: PHPUnit\\Framework\\TestResult->run(Object(Piwik\\Plugins\\Monolog\\tests\\Unit\\Processor\\ExceptionToTextProcessorTest))
#4 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestCase->run(Object(PHPUnit\\Framework\\TestResult))
#5 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#6 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#7 /vendor/phpunit/phpunit/src/TextUI/TestRunner.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#8 /vendor/phpunit/phpunit/src/TextUI/Command.php: PHPUnit\\TextUI\\TestRunner->doRun(Object(PHPUnit\\Framework\\TestSuite), Array, Array, true)
#9 /vendor/phpunit/phpunit/src/TextUI/Command.php: PHPUnit\\TextUI\\Command->run(Array, true)
#10 /vendor/phpunit/phpunit/phpunit: PHPUnit\\TextUI\\Command::main()
#11 {main},
caused by: caused by 2
#0 /vendor/phpunit/phpunit/src/Framework/TestCase.php: Piwik\\Plugins\\Monolog\\tests\\Unit\\Processor\\ExceptionToTextProcessorTest->testGetMessageAndWholeBacktraceShouldCombineCausedByExceptionBacktraces()
#1 /vendor/phpunit/phpunit/src/Framework/TestCase.php: PHPUnit\\Framework\\TestCase->runTest()
#2 /vendor/phpunit/phpunit/src/Framework/TestResult.php: PHPUnit\\Framework\\TestCase->runBare()
#3 /vendor/phpunit/phpunit/src/Framework/TestCase.php: PHPUnit\\Framework\\TestResult->run(Object(Piwik\\Plugins\\Monolog\\tests\\Unit\\Processor\\ExceptionToTextProcessorTest))
#4 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestCase->run(Object(PHPUnit\\Framework\\TestResult))
#5 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#6 /vendor/phpunit/phpunit/src/Framework/TestSuite.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#7 /vendor/phpunit/phpunit/src/TextUI/TestRunner.php: PHPUnit\\Framework\\TestSuite->run(Object(PHPUnit\\Framework\\TestResult))
#8 /vendor/phpunit/phpunit/src/TextUI/Command.php: PHPUnit\\TextUI\\TestRunner->doRun(Object(PHPUnit\\Framework\\TestSuite), Array, Array, true)
#9 /vendor/phpunit/phpunit/src/TextUI/Command.php: PHPUnit\\TextUI\\Command->run(Array, true)
#10 /vendor/phpunit/phpunit/phpunit: PHPUnit\\TextUI\\Command::main()
#11 {main}
EOI;

        $this->assertEquals($this->handleNewerPHPUnitTrace($expected), $wholeTrace);
    }

    private function handleNewerPHPUnitTrace($input)
    {
        if (version_compare(Version::id(), '9.0', '>=')) {
            $input = str_replace('TestRunner->doRun', 'TestRunner->run', $input);
        }

        return $input;
    }
}
