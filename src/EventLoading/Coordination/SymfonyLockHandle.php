<?php

declare(strict_types=1);

namespace App\EventLoading\Coordination;

use Symfony\Component\Lock\LockInterface;

/**
 * LockHandle wrapping a Symfony Lock instance.
 *
 * release() calls Symfony Lock release(). For the Postgres store, this runs
 * pg_advisory_unlock on the same connection that acquired the lock.
 */
final class SymfonyLockHandle implements LockHandle
{
    public function __construct(
        private readonly LockInterface $lock,
    ) {
    }

    public function release(): void
    {
        $this->lock->release();
    }
}
