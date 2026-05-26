<?php

declare(strict_types=1);

namespace App\EventLoading\Source;

/**
 * One event from a source.
 *
 * Events are immutable. The id is unique inside one source.
 * Bigger id means the event happened later.
 *
 * The payload holds the raw event data. The format depends on the source.
 * It can be a string, an array, or any other value. Storage decides how to save it.
 */
final class Event
{
    public function __construct(
        public readonly int $id,
        public readonly mixed $payload,
    ) {
    }
}
