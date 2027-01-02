<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Unit\CliMulti;

use Piwik\CliMulti\Process;
use Piwik\Filesystem;

/**
 * @group CliMulti
 */
class ProcessTest extends \PHPUnit\Framework\TestCase
{
    private $binPath;
    private $envPath;

    public function setUp(): void
    {
        parent::setUp();
        $this->binPath = PIWIK_INCLUDE_PATH . '/tmp/processtest';
        Filesystem::mkdir($this->binPath);
        file_put_contents($this->binPath . '/uname', "#!/bin/sh\ntouch " . $this->binPath . "/uname-called\n");
        chmod($this->binPath . '/uname', 0755);
        $this->envPath = getenv('PATH');
        putenv('PATH=' . $this->binPath . ':' . $this->envPath);
    }

    public function tearDown(): void
    {
        putenv('PATH=' . $this->envPath);
        Filesystem::unlinkRecursive($this->binPath, true);

        parent::tearDown();
    }

    public function testIsSupportedWithReasonDoesNotRunUname()
    {
        Process::isSupportedWithReason();

        $this->assertFileDoesNotExist($this->binPath . '/uname-called');
    }
}
