<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Tests\Unit\API;

use Countable;
use Iterator;
use PHPUnit\Framework\TestCase;
use Piwik\API\NoDefaultValue;
use Piwik\API\Proxy;
use Piwik\Http\BadRequestException;
use Piwik\Request;
use Piwik\Site;
use ReflectionMethod;

class ProxyTest extends TestCase
{
    public function testRecordsReadableMemberTypesOfUnionAndIntersectionParameters(): void
    {
        $api = new class {
            public function report(
                int|string $id,
                int|string|null $label,
                Site|int $idSite,
                Countable&Iterator $items,
                float|array $values = 1.5
            ): void {
            }
        };

        $proxy = new Proxy();
        $loadMetadata = new ReflectionMethod(Proxy::class, 'loadMethodMetadata');
        $loadMetadata->invoke($proxy, $api::class, new ReflectionMethod($api, 'report'));
        $parameters = $proxy->getParametersListWithTypes($api::class, 'report');

        $this->assertSame([
            'id' => 'string|int',
            'label' => 'string|int',
            'idSite' => 'int',
            'items' => null,
            'values' => 'array|float',
        ], array_combine(array_keys($parameters), array_column($parameters, 'type')));
        $this->assertTrue($parameters['label']['allowsNull']);
        $this->assertNull($parameters['label']['default']);
        $this->assertFalse($parameters['id']['allowsNull']);
        $this->assertSame(1.5, $parameters['values']['default']);
    }

    /**
     * @dataProvider getUnionValues
     */
    public function testReadsUnionParameterAsFirstMemberTypeAcceptingTheValue(string $type, array $request, $default, $expected): void
    {
        $this->assertSame($expected, $this->readParameter('getRequestParametersArray', $type, $request, $default));
        $this->assertSame($expected, $this->readParameter('getSanitizedRequestParametersArray', $type, $request, $default));
    }

    public function getUnionValues(): iterable
    {
        $noDefault = new NoDefaultValue();

        yield 'string wins over int, as in PHP' => ['string|int', ['p' => '5'], $noDefault, '5'];
        yield 'integer for int|float' => ['int|float', ['p' => '2'], $noDefault, 2];
        yield 'float for int|float' => ['int|float', ['p' => '1.5'], $noDefault, 1.5];
        yield 'float for a non-integer-format number' => ['int|float', ['p' => '42.0'], $noDefault, 42.0];
        yield 'float for exponent notation' => ['int|float', ['p' => '1e3'], $noDefault, 1000.0];
        yield 'native int kept for string|int' => ['string|int', ['p' => 1], $noDefault, 1];
        yield 'empty string with a string member and null default' => ['string|int', ['p' => ''], null, ''];
        yield 'native true for int|bool' => ['int|bool', ['p' => true], $noDefault, true];
        yield 'native false for int|bool' => ['int|bool', ['p' => false], $noDefault, false];
        yield 'array for array|string' => ['array|string', ['p' => ['a', 'b']], $noDefault, ['a', 'b']];
        yield 'string for array|string' => ['array|string', ['p' => 'abc'], $noDefault, 'abc'];
        yield 'bool when int does not accept the value' => ['int|bool', ['p' => 'true'], $noDefault, true];
        yield 'default when absent' => ['string|int', [], 7, 7];
        yield 'null default when absent' => ['string|int', [], null, null];
        yield 'default when no member type accepts the value' => ['int|bool', ['p' => 'abc'], 3, 3];
    }

    /**
     * @dataProvider getUnusableUnionValues
     */
    public function testRejectsUnusableUnionParameterWithoutDefault(string $reader, array $request): void
    {
        $this->expectException(BadRequestException::class);
        $this->readParameter($reader, 'int|bool', $request, new NoDefaultValue());
    }

    public function getUnusableUnionValues(): iterable
    {
        foreach (['getRequestParametersArray', 'getSanitizedRequestParametersArray'] as $reader) {
            yield "$reader, no member type accepts the value" => [$reader, ['p' => 'abc']];
            yield "$reader, absent" => [$reader, []];
            yield "$reader, empty" => [$reader, ['p' => '']];
        }
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    private function readParameter(string $reader, string $type, array $request, $default)
    {
        $parameters = ['p' => ['default' => $default, 'type' => $type, 'allowsNull' => $default === null]];
        $method = new ReflectionMethod(Proxy::class, $reader);
        $values = $method->invoke(
            new Proxy(),
            $parameters,
            $reader === 'getRequestParametersArray' ? new Request($request) : $request
        );

        return $values['p'];
    }
}
