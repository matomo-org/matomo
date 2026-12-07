<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Container;

use Piwik\Container\Container;
use Piwik\Exception\DI\DependencyException;
use Piwik\Exception\DI\NotFoundException;

/**
 * Static access to the DI container.
 *
 * Prefer constructor injection where core creates the class through the container (controllers, API classes,
 * Tasks, RecordBuilders). For the other container methods, get the {@link Container} itself with
 * `StaticContainer::get(Container::class)`.
 */
class StaticContainer
{
    /**
     * @var Container[]
     */
    private static array $containerStack = array();

    /**
     * Definitions to register in the container.
     *
     * @var array[]
     */
    private static array $definitions = array();

    /**
     * Use `StaticContainer::get(Container::class)` instead.
     *
     * @return Container
     * @internal
     */
    public static function getContainer()
    {
        if (empty(self::$containerStack)) {
            throw new ContainerDoesNotExistException("The root container has not been created yet.");
        }

        return end(self::$containerStack);
    }

    /**
     * @internal
     */
    public static function clearContainer()
    {
        self::pop();
    }

    /**
     * Only use this in tests.
     *
     * @internal
     */
    public static function push(Container $container)
    {
        self::$containerStack[] = $container;
    }

    /**
     * @internal
     */
    public static function pop()
    {
        array_pop(self::$containerStack);
    }

    /**
     * @internal
     */
    public static function addDefinitions(array $definitions)
    {
        self::$definitions[] = $definitions;
    }

    /**
     * Returns the container entry registered under the given name, such as a class or interface name. See
     * {@link Container::get()}, including the exceptions it throws; this method also throws an exception if the
     * container has not been created yet.
     *
     * @template T of object
     * @param class-string<T>|string $name Container entry name.
     * @return ($name is class-string<T> ? T : mixed) The resolved entry.
     * @throws NotFoundException|DependencyException
     * @api
     */
    public static function get($name)
    {
        return self::getContainer()->get($name);
    }

    /**
     * @internal
     */
    public static function getDefinitions()
    {
        return self::$definitions;
    }
}
