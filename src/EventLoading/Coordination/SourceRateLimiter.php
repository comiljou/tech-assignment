<?php

declare(strict_types=1);

namespace App\EventLoading\Coordination;

/**
 * Enforces the 200 ms gap between two requests to the same source.
 *
 * The gap is global. It applies across all loader instances on all servers.
 * The state is stored in the database in a small table.
 *
 * Suggested schema (Postgres):
 *
 *   CREATE TABLE source_rate_state (
 *       source_name      TEXT PRIMARY KEY,
 *       last_request_at  TIMESTAMPTZ NOT NULL
 *   );
 *
 *   -- waitForWindow reads last_request_at and sleeps the missing time.
 *   -- markRequested writes NOW() server-side. This avoids clock skew
 *   -- between loader hosts.
 *
 * The loader holds the source lock while it uses this rate limiter.
 * So the read and the write of last_request_at cannot race with another loader.
 */
interface SourceRateLimiter
{
    /**
     * Sleeps until at least 200 ms passed since the last request to this source.
     * Returns at once if more than 200 ms already passed.
     */
    public function waitForWindow(string $sourceName): void;

    /**
     * Records that a request to this source is about to start.
     *
     * Must be called BEFORE the network call.
     * If we call it after, a slow request can let the next loader send
     * its request too early and break the 200 ms gap.
     */
    public function markRequested(string $sourceName): void;
}
