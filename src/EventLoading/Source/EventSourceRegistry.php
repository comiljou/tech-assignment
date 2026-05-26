<?php

declare(strict_types=1);

namespace App\EventLoading\Source;

/**
 * Provides the list of sources to load events from.
 *
 * The list can come from a static config file or from a database table.
 * The loader calls all() once per loop iteration.
 * So a database-backed registry can pick up new sources without a restart.
 */
interface EventSourceRegistry
{
    /**
     * Returns all sources the loader should visit.
     *
     * @return iterable<EventSource>
     */
    public function all(): iterable;
}
