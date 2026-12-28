<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Tests\Unit\Plugin;

use PHPUnit\Framework\TestCase;
use Piwik\Plugin\ViewDataTable;
use Piwik\ViewDataTable\Config;
use Piwik\ViewDataTable\RequestConfig;

/**
 * @group Core
 * @group ViewDataTable
 */
class ViewDataTableTest extends TestCase
{
    protected function tearDown(): void
    {
        $_GET = [];
        parent::tearDown();
    }

    /**
     * @dataProvider getBooleanQueryValues
     */
    public function testBooleanConfigPropertiesAreConvertedFromTheQueryParameter(string $queryValue, bool $expected): void
    {
        $_GET = ['show_search' => $queryValue, 'show_goals' => $queryValue];

        $view = $this->overridePropertiesWithQueryParams();

        $this->assertSame($expected, $view->config->show_search);
        $this->assertSame($expected, $view->config->show_goals);
    }

    public function getBooleanQueryValues(): iterable
    {
        yield 'disabled' => ['0', false];
        yield 'enabled' => ['1', true];
    }

    public function testBooleanConfigPropertiesKeepTheirDefaultWithoutAQueryParameter(): void
    {
        $view = $this->overridePropertiesWithQueryParams();

        $this->assertTrue($view->config->show_search);
        $this->assertFalse($view->config->show_goals);
    }

    public function testRequestPropertiesWithABooleanDefaultKeepTheQueryValue(): void
    {
        // false means "not set" for these, so 1 is a limit or a column and not a flag
        $_GET = ['filter_limit' => '1', 'filter_sort_column' => '1'];

        $view = $this->overridePropertiesWithQueryParams();

        $this->assertSame('1', $view->requestConfig->filter_limit);
        $this->assertSame('1', $view->requestConfig->filter_sort_column);
    }

    private function overridePropertiesWithQueryParams(): ViewDataTable
    {
        $view = $this->getMockBuilder(ViewDataTable::class)->disableOriginalConstructor()->getMockForAbstractClass();
        $view->config = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        $view->config->overridableProperties = ['show_search', 'show_goals'];
        $view->requestConfig = new RequestConfig();

        $method = new \ReflectionMethod(ViewDataTable::class, 'overrideViewPropertiesWithQueryParams');
        $method->setAccessible(true);
        $method->invoke($view);

        return $view;
    }
}
