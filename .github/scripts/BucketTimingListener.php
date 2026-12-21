<?php

/**
 * Appends "<test file>\t<seconds>" per test class to tests/PHPUnit/bucket-timings.tsv, for update-bucket-timings.php.
 * Unlike JUnit times, the wall time includes setUpBeforeClass() and tearDownAfterClass(), where fixtures are set up.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestListener;
use PHPUnit\Framework\TestListenerDefaultImplementation;
use PHPUnit\Framework\TestSuite;

final class BucketTimingListener implements TestListener
{
    use TestListenerDefaultImplementation;

    private $startedAt = [];

    public function startTestSuite(TestSuite $suite): void
    {
        $this->startedAt[$suite->getName()] = microtime(true);
    }

    public function endTestSuite(TestSuite $suite): void
    {
        $class = $suite->getName();
        if (!class_exists($class, false)) {
            return; // bucket or data provider suite
        }

        $root = dirname(__DIR__, 2) . '/';
        $file = substr((string) (new ReflectionClass($class))->getFileName(), strlen($root));
        $seconds = round(microtime(true) - $this->startedAt[$class], 1);
        file_put_contents($root . 'tests/PHPUnit/bucket-timings.tsv', "$file\t$seconds\n", FILE_APPEND);
    }
}
