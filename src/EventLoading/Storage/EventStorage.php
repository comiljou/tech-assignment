<?php

declare(strict_types=1);

namespace App\EventLoading\Storage;

use App\EventLoading\Source\Event;

/**
 * Saves events to the central database.
 *
 * The cursor for each source is the biggest event id we already stored.
 * The cursor is derived from the events table itself.
 * There is no separate cursor column or cursor table.
 *
 * Why this design:
 *   - There is only one piece of state to write per commit. So the cursor
 *     and the events cannot get out of sync. Atomicity is a property of
 *     the schema, not a contract the implementer must remember.
 *   - Duplicate inserts are safe. The primary key (source_name, event_id)
 *     plus ON CONFLICT DO NOTHING handle the case where we retry a batch.
 *
 * Suggested schema (Postgres):
 *
 *   CREATE TABLE events (
 *       source_name TEXT   NOT NULL,
 *       event_id    BIGINT NOT NULL,
 *       payload     JSONB  NOT NULL,
 *       PRIMARY KEY (source_name, event_id)
 *   );
 *
 *   -- getCursor uses an index-only scan on the primary key.
 *   -- commit inserts with ON CONFLICT (source_name, event_id) DO NOTHING.
 *
 * Trade-off: if events are ever pruned from the table, MAX(event_id) can
 * go down. In that case, switch to a high-water-mark column in a small
 * source_cursor table and use GREATEST(...) on update. The interface stays
 * the same.
 */
interface EventStorage
{
    /**
     * Returns the biggest event id we already stored for this source.
     * Returns 0 if we never stored any event for this source.
     */
    public function getCursor(string $sourceName): int;

    /**
     * Saves all events for one source in one database transaction.
     *
     * Safe to call again with the same events. The database will not store them twice.
     * The cursor moves forward as a side effect of the insert. There is no separate
     * cursor write to remember.
     *
     * @param Event[] $events Events from one source. The order inside the array does not matter.
     */
    public function commit(string $sourceName, array $events): void;
}
