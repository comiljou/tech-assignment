<?php

declare(strict_types=1);

namespace App\EventLoading\Source;

/**
 * A remote source of events.
 *
 * Each source has a unique name. The name does not change over time.
 * The source returns events with id bigger than the given afterId.
 * The events come back sorted by id, from small to big.
 *
 * The interface does not care about the network protocol or the data format.
 * A concrete class can use HTTP, gRPC, or anything else.
 */
interface EventSource
{
    /**
     * Returns the unique name of this source.
     */
    public function name(): string;

    /**
     * Gets new events from the source.
     *
     * @param int $afterId The last known event id. The source returns events with id > afterId.
     * @param int $limit   Maximum number of events to return. Up to 1000.
     *
     * @return Event[] Events sorted by id, from small to big. Empty array if no new events.
     *
     * @throws EventSourceUnavailable When the source cannot be reached or returns an error.
     */
    public function fetch(int $afterId, int $limit): array;
}
