<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Concurrency;

/**
 * Creates {@link Lock} instances that store their locks in the configured lock backend. Get it through constructor
 * injection, or with `StaticContainer::get(LockFactory::class)` where injection is not available.
 *
 * @api
 */
class LockFactory
{
    /**
     * @internal
     */
    public function __construct(private readonly LockBackend $backend)
    {
    }

    /**
     * Creates a lock for the given namespace, which {@link Lock::acquireLock()} puts in front of each id to form the
     * lock's key. Use a namespace that starts with your plugin's name.
     *
     * Throws an `InvalidArgumentException` if the namespace is longer than 38 characters.
     *
     * @param string $namespace The namespace of the lock, at most 38 characters.
     * @return Lock A lock that holds no lock yet.
     */
    public function create(string $namespace): Lock
    {
        return new Lock($this->backend, $namespace);
    }
}
