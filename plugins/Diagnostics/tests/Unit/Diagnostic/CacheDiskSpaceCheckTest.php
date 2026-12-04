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
    /**
     * @var array<string, array>
     */
    private $translatedArguments = array();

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
        $results = $this->makeCheck(104857600)->execute();

        $this->assertSame(DiagnosticResult::STATUS_OK, $results[0]->getStatus());
    }

    public function testExecuteReturnsWarningWhenLessThanTheMinimumIsLeft()
    {
        $results = $this->makeCheck(50 * 1024 * 1024)->execute();

        $this->assertCount(1, $results);
        $this->assertSame(DiagnosticResult::STATUS_WARNING, $results[0]->getStatus());
        $comment = $results[0]->getItems()[0]->getComment();
        $this->assertSame('50 M<br />Diagnostics_CacheDiskSpaceWarning', $comment);
        $this->assertSame(
            array('Diagnostics_CacheDiskSpaceWarning' => array('100 MB', '<code>/tmp/cache/</code>')),
            $this->translatedArguments
        );
    }

    public function testExecuteEscapesTheCacheDirectoryInTheWarning()
    {
        $check = $this->makeCheck(1024, '/tmp/<b>&cache</b>/');

        $check->execute();

        $this->assertSame(
            array('100 MB', '<code>/tmp/&lt;b&gt;&amp;cache&lt;/b&gt;/</code>'),
            $this->translatedArguments['Diagnostics_CacheDiskSpaceWarning']
        );
    }

    public function testExecuteReturnsWarningWhenJustBelowTheMinimumIsLeft()
    {
        $results = $this->makeCheck(104857599)->execute();

        $this->assertSame(DiagnosticResult::STATUS_WARNING, $results[0]->getStatus());
        $this->assertStringStartsWith('99.9 M<br />', $results[0]->getItems()[0]->getComment());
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
        $freeBytes = function_exists('disk_free_space') ? @disk_free_space(sys_get_temp_dir()) : false;
        if ($freeBytes === false) {
            $this->markTestSkipped('Free disk space cannot be determined on this system.');
        }

        $check = new CacheDiskSpaceCheck($this->makeTranslator(), sys_get_temp_dir());

        $results = $check->execute();

        $expectedStatus = $freeBytes >= 104857600 ? DiagnosticResult::STATUS_OK : DiagnosticResult::STATUS_WARNING;
        $this->assertCount(1, $results);
        $this->assertSame($expectedStatus, $results[0]->getStatus());
    }

    private function makeCheck($freeBytes, $cachePath = '/tmp/cache/'): CacheDiskSpaceCheck
    {
        return new class ($this->makeTranslator(), $cachePath, $freeBytes) extends CacheDiskSpaceCheck {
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
        $this->translatedArguments = array();

        $translator = $this->createMock(Translator::class);
        $translator->method('translate')->willReturnCallback(function ($key, $args = array()) {
            if (!empty($args)) {
                $this->translatedArguments[$key] = $args;
            }

            return $key;
        });

        return $translator;
    }
}
