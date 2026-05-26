<?php

declare(strict_types=1);

namespace App\EventLoading\Loader;

use App\EventLoading\Coordination\SourceLock;
use App\EventLoading\Coordination\SourceRateLimiter;
use App\EventLoading\Source\EventSource;
use App\EventLoading\Source\EventSourceRegistry;
use App\EventLoading\Source\EventSourceUnavailable;
use App\EventLoading\Storage\EventStorage;
use Psr\Log\LoggerInterface;

/**
 * Main event loader.
 *
 * Runs an endless loop. Each loop pass visits every source once in order.
 * For one source the loader does these steps:
 *   1. Try to lock the source. Skip if another loader has it.
 *   2. Wait for the 200 ms gap to pass since the last request to this source.
 *   3. Read the cursor (the biggest event id we already saved).
 *   4. Mark the request time BEFORE the network call.
 *   5. Fetch new events from the source.
 *   6. Save the events to the database. The cursor moves as a side effect.
 *   7. Release the lock.
 *
 * Many loader instances can run together on different servers.
 * They share state through the database. Two loaders never fetch the same
 * source at the same time because of the lock. Two loaders never break the
 * 200 ms gap because the rate limiter reads from the same shared state.
 *
 * If a source is down, the loader writes a warning to the log and goes on
 * to the next source. The loop does not stop.
 *
 * If nothing happened in a full pass (all sources were locked by other
 * loaders or the registry is empty), the loader sleeps for a short time
 * to avoid a busy loop.
 */
final class EventLoader
{
    public function __construct(
        private readonly EventSourceRegistry $sources,
        private readonly EventStorage $storage,
        private readonly SourceLock $lock,
        private readonly SourceRateLimiter $rateLimiter,
        private readonly LoggerInterface $logger,
        private readonly int $batchSize = 1000,
        private readonly int $idleSleepMicroseconds = 100_000,
    ) {
    }

    /**
     * Runs the loader.
     *
     * The optional $shouldContinue callable lets the caller stop the loop
     * from outside. The console command uses it to handle SIGTERM. The
     * loop checks the callable before each source and at the top of each
     * loop pass. So shutdown is fast and clean.
     *
     * @param (callable(): bool)|null $shouldContinue Returns true to keep running. Default: forever.
     */
    public function run(?callable $shouldContinue = null): void
    {
        $shouldContinue ??= static fn (): bool => true;

        while ($shouldContinue()) {
            $anyWorkDone = false;

            foreach ($this->sources->all() as $source) {
                if (!$shouldContinue()) {
                    return;
                }
                if ($this->processSource($source)) {
                    $anyWorkDone = true;
                }
            }

            // If every source was locked by another loader (or the registry was empty),
            // sleep a little. This stops the loop from spinning on the CPU.
            if (!$anyWorkDone && $shouldContinue()) {
                usleep($this->idleSleepMicroseconds);
            }
        }
    }

    /**
     * Visits one source.
     *
     * Returns true if the loader got the lock and ran the full cycle for this source.
     * Returns false if another loader had the lock and we skipped this source.
     */
    private function processSource(EventSource $source): bool
    {
        $name = $source->name();

        $handle = $this->lock->tryAcquire($name);
        if ($handle === null) {
            return false;
        }

        try {
            $this->rateLimiter->waitForWindow($name);
            $cursor = $this->storage->getCursor($name);

            // markRequested must run BEFORE the network call.
            // If we ran it after fetch and the fetch was slow, the next loader
            // could start its own fetch too early and break the 200 ms gap.
            $this->rateLimiter->markRequested($name);

            $events = $source->fetch($cursor, $this->batchSize);

            if ($events !== []) {
                $this->storage->commit($name, $events);
            }
        } catch (EventSourceUnavailable $e) {
            // Source is down. Log it and move on to the next source.
            // We do not catch other exceptions on purpose. Storage errors
            // and bugs should fail loud so the process supervisor can restart us.
            $this->logger->warning(
                'Event source unavailable. Skipping until next loop pass.',
                ['source' => $name, 'exception' => $e],
            );
        } finally {
            $handle->release();
        }

        return true;
    }
}
