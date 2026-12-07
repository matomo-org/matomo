<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Container;

use DI\Container as DIContainer;
use DI\Definition\Source\MutableDefinitionSource;
use DI\Proxy\ProxyFactoryInterface;
use Piwik\Exception\DI\DependencyException;
use Piwik\Exception\DI\NotFoundException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * The DI container. Plugins get it through constructor injection, or with `StaticContainer::get(Container::class)`
 * where injection is not available.
 */
class Container extends DIContainer implements ContainerInterface
{
    public function __construct(
        ?MutableDefinitionSource $definitionSource = null,
        ?ProxyFactoryInterface $proxyFactory = null,
        ?ContainerInterface $wrapperContainer = null
    ) {
        parent::__construct($definitionSource, $proxyFactory, $wrapperContainer);
        // ensure this container class can be resolved
        $this->resolvedEntries[self::class] = $this;
    }

    /**
     * Returns the entry registered under the given name, such as a class or interface name. An existing class without
     * an entry is created through autowiring; the entry is created once and returned again on later calls.
     *
     * Throws a {@link NotFoundException} if the name is neither an entry nor an existing class or interface, and a
     * {@link DependencyException} if the entry cannot be resolved, e.g. an interface without an entry. A dependency
     * that is missing or cannot be resolved leads to one of the two.
     *
     * @template T of object
     * @param class-string<T>|string $name Container entry name.
     * @return ($name is class-string<T> ? T : mixed) The resolved entry.
     * @api
     */
    public function get(string $name): mixed
    {
        try {
            return parent::get($name);
        } catch (\DI\NotFoundException $e) {
            throw new NotFoundException($e->getMessage(), $e->getCode(), $e);
        } catch (ContainerExceptionInterface $e) {
            throw $this->toDependencyException($e);
        }
    }

    /**
     * Resolves the entry registered under the given name, such as a class name, without storing the result: a class or
     * factory entry is created again on every call, while an entry set as a value is returned as it is. For a class,
     * `$parameters` set its constructor parameters by name.
     *
     * Throws the same exceptions as {@link get()}.
     *
     * @template T of object
     * @param class-string<T>|string $name Container entry name.
     * @param array<string, mixed> $parameters Parameters to use, indexed by parameter name.
     * @return ($name is class-string<T> ? T : mixed) The resolved entry.
     * @api
     */
    public function make(string $name, array $parameters = []): mixed
    {
        try {
            return parent::make($name, $parameters);
        } catch (\DI\NotFoundException $e) {
            throw new NotFoundException($e->getMessage(), $e->getCode(), $e);
        } catch (ContainerExceptionInterface $e) {
            throw $this->toDependencyException($e);
        }
    }

    /**
     * Returns whether the container can provide an entry for the given name, as a registered entry or by autowiring a
     * class. `true` does not guarantee that the entry can be created, e.g. if a constructor parameter cannot be
     * resolved.
     *
     * @param string $id Container entry name.
     * @api
     */
    public function has(string $id): bool
    {
        return parent::has($id);
    }

    /**
     * Registers the given value under the given name for {@link get()} and {@link has()}, replacing an existing entry;
     * objects that already received the old value keep it. Unless the value is a closure, {@link make()} keeps using
     * an existing definition of that name.
     *
     * @param string $name Container entry name.
     * @param mixed $value The entry value. A closure is not stored as value but called to create the entry when it
     *                     is first requested.
     * @api
     */
    public function set(string $name, mixed $value): void
    {
        parent::set($name, $value);
    }

    private function toDependencyException(ContainerExceptionInterface $e): \Throwable
    {
        // PHP-DI adds the entry being resolved to the message of a nested InvalidDefinition, so keep those until the
        // outermost entry failed
        if (!$e instanceof \DI\DependencyException && $this->entriesBeingResolved !== []) {
            return $e;
        }

        return new DependencyException($e->getMessage(), $e->getCode(), $e);
    }

    public function injectOn(object $instance): object
    {
        try {
            return parent::injectOn($instance);
        } catch (\DI\DependencyException $e) {
            throw new DependencyException($e->getMessage(), $e->getCode(), $e);
        }
    }
}
