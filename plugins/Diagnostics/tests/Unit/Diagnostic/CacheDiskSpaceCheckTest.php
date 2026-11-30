<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Diagnostics\tests\Unit\Diagnostic;

use Piwik\Plugins\Diagnostics\Diagnostic\CacheDiskSpaceCheck;
use Piwik\Plugins\Diagnostics\Diagnostic\DiagnosticResult;
use Piwik\Translation\Translator;

/**
 * @group Diagnostics
 * @group CacheDiskSpaceCheckTest
 * @group Plugins
 */
class CacheDiskSpaceCheckTest extends \PHPUnit\Framework\TestCase
{
    public function testExecuteReturnsOkWhenEnoughSpaceIsLeft()
    {
        $results = $this->makeCheck(5 * 1024 * 1024 * 1024)->execute();

        $this->assertCount(1, $results);
        $this->assertSame(DiagnosticResult::STATUS_OK, $results[0]->getStatus());
        $this->assertSame('Diagnostics_CacheDiskSpace', $results[0]->getLabel());
        $this->assertSame('', $results[0]->getItems()[0]->getComment());
    }

    public function testExecuteReturnsOkWhenExactlyTheMinimumIsLeft()
    {
        $results = $this->makeCheck(CacheDiskSpaceCheck::MIN_FREE_SPACE_MB * 1024 * 1024)->execute();

        $this->assertSame(DiagnosticResult::STATUS_OK, $results[0]->getStatus());
    }

    public function testExecuteReturnsWarningWhenLessThanTheMinimumIsLeft()
    {
        $results = $this->makeCheck(50 * 1024 * 1024)->execute();

        $this->assertCount(1, $results);
        $this->assertSame(DiagnosticResult::STATUS_WARNING, $results[0]->getStatus());
        $comment = $results[0]->getItems()[0]->getComment();
        $this->assertStringContainsString('Diagnostics_CacheDiskSpaceWarning', $comment);
        $this->assertStringContainsString('50', $comment);
    }

    public function testExecuteReturnsWarningWhenJustBelowTheMinimumIsLeft()
    {
        $results = $this->makeCheck(CacheDiskSpaceCheck::MIN_FREE_SPACE_MB * 1024 * 1024 - 1)->execute();

        $this->assertSame(DiagnosticResult::STATUS_WARNING, $results[0]->getStatus());
    }

    public function testExecuteReturnsWarningWhenNoSpaceIsLeft()
    {
        $results = $this->makeCheck(0)->execute();

        $this->assertSame(DiagnosticResult::STATUS_WARNING, $results[0]->getStatus());
    }

    public function testExecuteReturnsNoResultWhenFreeSpaceIsUnknown()
    {
        $this->assertSame(array(), $this->makeCheck(null)->execute());
    }

    public function testExecuteReturnsNoResultWhenCacheDirectoryDoesNotExist()
    {
        $check = new CacheDiskSpaceCheck($this->makeTranslator(), '/this/path/does/not/exist/');

        $this->assertSame(array(), $check->execute());
    }

    public function testExecuteReadsRealDiskSpaceOfAnExistingDirectory()
    {
        $check = new CacheDiskSpaceCheck($this->makeTranslator(), sys_get_temp_dir());

        $results = $check->execute();

        if (empty($results)) {
            $this->markTestSkipped('Free disk space cannot be determined on this system.');
        }

        $this->assertContains($results[0]->getStatus(), array(DiagnosticResult::STATUS_OK, DiagnosticResult::STATUS_WARNING));
    }

    private function makeCheck($freeBytes): CacheDiskSpaceCheck
    {
        return new class ($this->makeTranslator(), '/tmp/cache/', $freeBytes) extends CacheDiskSpaceCheck {
            private $freeBytes;

            public function __construct(Translator $translator, $cachePath, $freeBytes)
            {
                parent::__construct($translator, $cachePath);
                $this->freeBytes = $freeBytes;
            }

            protected function getFreeDiskSpaceInBytes()
            {
                return $this->freeBytes;
            }
        };
    }

    private function makeTranslator(): Translator
    {
        $translator = $this->createMock(Translator::class);
        $translator->method('translate')->willReturnCallback(function ($key) {
            return $key;
        });

        return $translator;
    }
}
