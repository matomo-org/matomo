<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Tests\Unit\Concurrency;

use PHPUnit\Framework\TestCase;
use Piwik\Concurrency\LockFactory;
use Piwik\Tests\Framework\Mock\Concurrency\LockBackend\InMemoryLockBackend;

/**
 * @group Core
 */
class LockFactoryTest extends TestCase
{
    public function testCreatedLockUsesTheBackendWithTheNamespaceAsKeyPrefix(): void
    {
        $backend = new InMemoryLockBackend();
        $lock = (new LockFactory($backend))->create('LockFactoryTest');

        self::assertFalse($lock->isLocked());
        self::assertTrue($lock->acquireLock('one', 60));
        self::assertTrue($lock->isLocked());
        self::assertNotEmpty($backend->get('LockFactoryTestone'));

        $lock->unlock();

        self::assertFalse($lock->isLocked());
        self::assertEmpty($backend->get('LockFactoryTestone'));
    }

    public function testLocksOfTheSameNamespaceExcludeEachOther(): void
    {
        $factory = new LockFactory(new InMemoryLockBackend());
        $first = $factory->create('LockFactoryTest');
        $second = $factory->create('LockFactoryTest');

        self::assertTrue($first->acquireLock('one', 60));
        self::assertFalse($second->acquireLock('one', 60));
        self::assertTrue($second->acquireLock('two', 60));

        $first->unlock();

        self::assertTrue($factory->create('LockFactoryTest')->acquireLock('one', 60));
    }

    public function testNamespaceOfUpTo38CharactersIsAccepted(): void
    {
        $lock = (new LockFactory(new InMemoryLockBackend()))->create(str_repeat('a', 38));

        self::assertTrue($lock->acquireLock('one', 60));
    }

    public function testLongerNamespaceIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new LockFactory(new InMemoryLockBackend()))->create(str_repeat('a', 39));
    }
}
