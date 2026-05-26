<?php

declare(strict_types=1);

namespace App\EventLoading\Coordination;

/**
 * Mutual exclusion for one source across all loader instances.
 *
 * Lives in DB
 */
interface SourceLock
{
    /**
     * Tries to lock the source. Does not block.
     *
     * @return LockHandle|null A handle on success. Null if another loader holds the lock.
     */
    public function tryAcquire(string $sourceName): ?LockHandle;
}
