<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Tests\Unit\Container;

use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Piwik\Container\Container;
use Piwik\Container\StaticContainer;
use Piwik\Exception\DI\DependencyException;
use Piwik\Exception\DI\NotFoundException;
use Psr\Container\ContainerInterface;

/**
 * @group Core
 * @group Container
 */
class ContainerTest extends TestCase
{
    public function testGetReturnsTheContainerItself(): void
    {
        $container = $this->makeContainer();

        self::assertSame($container, $container->get(Container::class));
    }

    /**
     * @dataProvider getFailingEntries
     * @param class-string<\Throwable> $expectedException
     */
    public function testGetThrowsMatomoExceptions(string $name, string $expectedException): void
    {
        $this->expectException($expectedException);

        $this->makeContainer()->get($name);
    }

    /**
     * @dataProvider getFailingEntries
     * @param class-string<\Throwable> $expectedException
     */
    public function testMakeThrowsMatomoExceptions(string $name, string $expectedException): void
    {
        $this->expectException($expectedException);

        $this->makeContainer()->make($name);
    }

    /**
     * @return iterable<string, array{string, class-string<\Throwable>}>
     */
    public function getFailingEntries(): iterable
    {
        yield 'unknown name' => ['test.unknown', NotFoundException::class];
        yield 'interface without entry' => [ContainerTestInterface::class, DependencyException::class];
        yield 'abstract class' => [ContainerTestAbstractClass::class, DependencyException::class];
        yield 'unresolvable constructor parameter' => [ContainerTestNeedsInterface::class, DependencyException::class];
        yield 'circular dependency' => [ContainerTestCircularA::class, DependencyException::class];
    }

    public function testDependencyExceptionNamesTheEntryThatCouldNotBeResolved(): void
    {
        try {
            $this->makeContainer()->get(ContainerTestNeedsInterface::class);
            self::fail('Expected exception was not thrown.');
        } catch (DependencyException $e) {
            self::assertStringContainsString(
                'Entry "' . ContainerTestNeedsInterface::class . '" cannot be resolved',
                $e->getMessage()
            );
            self::assertStringContainsString(ContainerTestInterface::class, $e->getMessage());
        }
    }

    public function testDependencyExceptionNamesEveryEntryOfACircularDependency(): void
    {
        try {
            $this->makeContainer()->get(ContainerTestCircularA::class);
            self::fail('Expected exception was not thrown.');
        } catch (DependencyException $e) {
            self::assertStringStartsWith(
                'Entry "' . ContainerTestCircularA::class . '" cannot be resolved: Entry "'
                . ContainerTestCircularB::class . '" cannot be resolved: Circular dependency',
                $e->getMessage()
            );
        }
    }

    public function testFactoryCanCatchDependencyExceptionOfANestedEntry(): void
    {
        $container = $this->makeContainer([
            'test.factory' => function (ContainerInterface $c) {
                try {
                    return $c->get(ContainerTestInterface::class);
                } catch (DependencyException $e) {
                    return 'fallback';
                }
            },
        ]);

        self::assertSame('fallback', $container->get('test.factory'));
        self::assertSame('fallback', $container->make('test.factory'));
    }

    public function testMissingEntryInFactoryThrowsDependencyExceptionNamingTheFactoryEntry(): void
    {
        $container = $this->makeContainer([
            'test.factory' => function (ContainerInterface $c) {
                return $c->get('test.unknown');
            },
        ]);

        foreach (['get', 'make'] as $method) {
            try {
                $container->$method('test.factory');
                self::fail('Expected exception was not thrown.');
            } catch (DependencyException $e) {
                self::assertStringStartsWith('Entry "test.factory" cannot be resolved: ', $e->getMessage());
                self::assertStringContainsString('test.unknown', $e->getMessage());
            }
        }
    }

    public function testGetPassesOnExceptionsOfTheConstructor(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('constructor failed');

        $this->makeContainer()->get(ContainerTestThrowingConstructor::class);
    }

    public function testMakeUsesTheGivenParametersAndCreatesANewInstance(): void
    {
        $container = $this->makeContainer();

        $first = $container->make(ContainerTestWithParameter::class, ['value' => 'first']);
        $second = $container->make(ContainerTestWithParameter::class, ['value' => 'second']);

        self::assertSame('first', $first->value);
        self::assertSame('second', $second->value);
    }

    public function testHas(): void
    {
        $container = $this->makeContainer(['test.entry' => 'value']);

        self::assertTrue($container->has('test.entry'));
        self::assertTrue($container->has(ContainerTestWithParameter::class));
        self::assertFalse($container->has('test.unknown'));
        self::assertFalse($container->has(ContainerTestInterface::class));
    }

    public function testSetReplacesAnEntry(): void
    {
        $container = $this->makeContainer(['test.entry' => 'old']);
        self::assertSame('old', $container->get('test.entry'));

        $container->set('test.entry', 'new');

        self::assertSame('new', $container->get('test.entry'));
    }

    public function testSetWithClosureDefinesAFactory(): void
    {
        $container = $this->makeContainer();

        $container->set('test.entry', function () {
            return new ContainerTestWithParameter('created');
        });

        $entry = $container->get('test.entry');
        self::assertInstanceOf(ContainerTestWithParameter::class, $entry);
        self::assertSame('created', $entry->value);
        self::assertSame($entry, $container->get('test.entry'));
    }

    public function testSetWithDefinitionReplacesTheDefinitionUsedByMake(): void
    {
        $container = $this->makeContainer([
            'test.entry' => \DI\create(ContainerTestWithParameter::class)->constructor('old'),
        ]);

        $container->set('test.entry', \DI\create(ContainerTestWithParameter::class)->constructor('new'));

        $entry = $container->make('test.entry');
        self::assertInstanceOf(ContainerTestWithParameter::class, $entry);
        self::assertSame('new', $entry->value);
    }

    public function testStaticContainerGetDoesNotWrapExceptionsTwice(): void
    {
        StaticContainer::push($this->makeContainer());

        try {
            StaticContainer::get('test.unknown');
            self::fail('Expected exception was not thrown.');
        } catch (NotFoundException $e) {
            self::assertInstanceOf(\DI\NotFoundException::class, $e->getPrevious());
            self::assertNotInstanceOf(NotFoundException::class, $e->getPrevious());
        } finally {
            StaticContainer::pop();
        }
    }

    /**
     * @param array<string, mixed> $definitions
     */
    private function makeContainer(array $definitions = []): Container
    {
        $builder = new ContainerBuilder(Container::class);
        $builder->addDefinitions($definitions);

        $container = $builder->build();
        self::assertInstanceOf(Container::class, $container);

        return $container;
    }
}

interface ContainerTestInterface
{
}

abstract class ContainerTestAbstractClass
{
}

class ContainerTestNeedsInterface
{
    public function __construct(public ContainerTestInterface $dependency)
    {
    }
}

class ContainerTestCircularA
{
    public function __construct(public ContainerTestCircularB $dependency)
    {
    }
}

class ContainerTestCircularB
{
    public function __construct(public ContainerTestCircularA $dependency)
    {
    }
}

class ContainerTestThrowingConstructor
{
    public function __construct()
    {
        throw new \RuntimeException('constructor failed');
    }
}

class ContainerTestWithParameter
{
    public function __construct(public string $value)
    {
    }
}
