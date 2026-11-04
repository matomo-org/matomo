<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Unit;

use Piwik\Filechecks;
use Piwik\Filesystem;

/**
 * @group Core
 */
class FilechecksTest extends \PHPUnit\Framework\TestCase
{
    private $binPath;
    private $envPath;

    public function setUp(): void
    {
        parent::setUp();
        $this->binPath = PIWIK_INCLUDE_PATH . '/tmp/filecheckstest';
        Filesystem::mkdir($this->binPath);
        file_put_contents($this->binPath . '/whoami', "#!/bin/sh\necho fake-whoami\n");
        chmod($this->binPath . '/whoami', 0755);
        $this->envPath = getenv('PATH');
        putenv('PATH=' . $this->binPath . ':' . $this->envPath);
    }

    public function tearDown(): void
    {
        putenv('PATH=' . $this->envPath);
        Filesystem::unlinkRecursive($this->binPath, true);

        parent::tearDown();
    }

    public function testGetUserDoesNotRunWhoami()
    {
        $this->assertSame(posix_getpwuid(posix_geteuid())['name'], Filechecks::getUser());
    }
}
