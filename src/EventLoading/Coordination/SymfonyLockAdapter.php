<?php

declare(strict_types=1);

namespace App\EventLoading\Coordination;

use Symfony\Component\Lock\LockFactory;

/**
 * SourceLock backed by Symfony Lock.
 *
 * In production the LockFactory should use the Postgres advisory lock store
 * (Symfony\Component\Lock\Store\PostgreSqlStore). With that store:
 *   - The lock key is the string we pass. Symfony hashes it to a bigint
 *     for the pg_try_advisory_lock call.
 *   - The lock auto-releases when the database connection closes.
 *     If the loader process dies, the connection ends, and the lock goes away.
 *   - There is no TTL.
 *
 * Other Symfony Lock stores (Redis, file, etc.) work with this adapter too,
 * but they have different behaviour around TTL and crash recovery.
 */
final class SymfonyLockAdapter implements SourceLock
{
    public function __construct(
        private readonly LockFactory $lockFactory,
    ) {
    }

    public function tryAcquire(string $sourceName): ?LockHandle
    {
        $lock = $this->lockFactory->createLock('event-source:' . $sourceName);
        if (!$lock->acquire(false)) {
            return null;
        }

        return new SymfonyLockHandle($lock);
    }
}
