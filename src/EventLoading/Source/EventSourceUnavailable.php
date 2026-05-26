<?php

declare(strict_types=1);

namespace App\EventLoading\Source;

/**
 * Thrown when a source cannot be reached or returns a bad response.
 *
 * Common reasons:
 *   - the network is down
 *   - the source returns a 5xx server error
 *   - the source returns data that does not match the expected format
 *
 * The loader catches this exception, writes a warning to the log,
 * and moves on to the next source. The current loop does not stop.
 */
final class EventSourceUnavailable extends \RuntimeException
{
}
