<?php

declare(strict_types=1);

namespace App\EventLoading\Coordination;

/**
 * A held lock. The loader calls release() when the work for one source is done.
 *
 * The handle is returned by SourceLock::tryAcquire().
 * One handle belongs to one lock. Do not share a handle between threads.
 */
interface LockHandle
{
    /**
     * Releases the lock so that other loaders can pick up this source.
     */
    public function release(): void;
}
