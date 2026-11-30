<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CoreAdminHome\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\CoreAdminHome\OptOutManager;

/**
 * @group CoreAdminHome
 * @group OptOutStylingTest
 * @group Plugins
 */
class OptOutStylingTest extends TestCase
{
    private $backupGet;
    private $backupPost;

    protected function setUp(): void
    {
        parent::setUp();

        $this->backupGet = $_GET;
        $this->backupPost = $_POST;
        $_GET = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_GET = $this->backupGet;
        $_POST = $this->backupPost;

        parent::tearDown();
    }

    /**
     * @dataProvider getValidLineHeights
     */
    public function testLineHeightUrlParameterIsAddedToStyling(string $lineHeight): void
    {
        $_GET['lineHeight'] = $lineHeight;

        $this->assertSame('body { line-height: ' . $lineHeight . '; }', $this->getStyling());
    }

    public function getValidLineHeights(): array
    {
        return [
            'unitless number' => ['1.5'],
            'integer' => ['2'],
            'zero' => ['0'],
            'no leading digit' => ['.5'],
            'pixels' => ['20px'],
            'points' => ['14pt'],
            'em' => ['1.2em'],
            'rem' => ['1.25rem'],
            'percentage' => ['150%'],
        ];
    }

    /**
     * @dataProvider getInvalidLineHeights
     */
    public function testInvalidLineHeightUrlParameterIsRejected(string $lineHeight): void
    {
        $_GET['lineHeight'] = $lineHeight;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The URL parameter lineHeight value of');

        $this->getStyling();
    }

    public function getInvalidLineHeights(): array
    {
        return [
            'unknown unit' => ['2furlongs'],
            'css injection' => ['1; background: url(x)'],
            'negative number' => ['-1'],
            'trailing newline' => ["1.5\n"],
            'text' => ['tall'],
            'trailing dot' => ['1.'],
            'trailing dot with unit' => ['1.px'],
            'only a dot' => ['.'],
        ];
    }

    public function testStylingWithoutLineHeightIsUnchanged(): void
    {
        $_GET['fontSize'] = '13px';

        $this->assertSame('body { font-size: 13px; }', $this->getStyling());
    }

    public function testLineHeightCanBeCombinedWithOtherStyleParameters(): void
    {
        $_GET = [
            'fontSize' => '13px',
            'fontFamily' => 'sans-serif',
            'lineHeight' => '1.6',
            'fontColor' => '333',
            'backgroundColor' => 'fff',
        ];

        $this->assertSame(
            'body { font-size: 13px; font-family: sans-serif; line-height: 1.6; color: #333; background-color: #fff; }',
            $this->getStyling()
        );
    }

    private function getStyling(): string
    {
        $method = new \ReflectionMethod(OptOutManager::class, 'optOutStyling');
        $method->setAccessible(true);

        return $method->invoke(new OptOutManager());
    }
}
