<?php

declare(strict_types=1);

namespace App\Tests\EventLoading\Loader;

use App\EventLoading\Coordination\LockHandle;
use App\EventLoading\Coordination\SourceLock;
use App\EventLoading\Coordination\SourceRateLimiter;
use App\EventLoading\Loader\EventLoader;
use App\EventLoading\Source\Event;
use App\EventLoading\Source\EventSource;
use App\EventLoading\Source\EventSourceRegistry;
use App\EventLoading\Source\EventSourceUnavailable;
use App\EventLoading\Storage\EventStorage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Tests for the EventLoader orchestrator.
 *
 * All collaborators are mocked. The tests check the orchestration logic only:
 *   - which methods are called
 *   - in which order
 *   - with which arguments
 *   - that the lock is always released
 *   - that errors from the source are caught and logged
 */
final class EventLoaderTest extends TestCase
{
    #[Test]
    public function commits_events_returned_by_the_source(): void
    {
        $events = [new Event(101, ['x' => 1]), new Event(102, ['x' => 2])];

        $source = $this->makeSource('orders');
        $source->method('fetch')->with(100, 1000)->willReturn($events);

        $storage = $this->createMock(EventStorage::class);
        $storage->method('getCursor')->with('orders')->willReturn(100);
        $storage->expects($this->once())
            ->method('commit')
            ->with('orders', $events);

        $loader = $this->buildLoader([$source], $storage);
        $loader->run($this->runForOnePass(1));
    }

    #[Test]
    public function skips_source_when_another_loader_holds_the_lock(): void
    {
        $source = $this->makeSource('orders');
        $source->expects($this->never())->method('fetch');

        $lock = $this->createMock(SourceLock::class);
        $lock->method('tryAcquire')->willReturn(null);

        $storage = $this->createMock(EventStorage::class);
        $storage->expects($this->never())->method('getCursor');
        $storage->expects($this->never())->method('commit');

        $rateLimiter = $this->createMock(SourceRateLimiter::class);
        $rateLimiter->expects($this->never())->method('waitForWindow');
        $rateLimiter->expects($this->never())->method('markRequested');

        $loader = new EventLoader(
            $this->makeRegistry([$source]),
            $storage,
            $lock,
            $rateLimiter,
            new NullLogger(),
        );
        $loader->run($this->runForOnePass(1));
    }

    #[Test]
    public function logs_warning_and_releases_lock_when_source_is_unavailable(): void
    {
        $source = $this->makeSource('orders');
        $source->method('fetch')->willThrowException(
            new EventSourceUnavailable('connection refused'),
        );

        $handle = $this->createMock(LockHandle::class);
        $handle->expects($this->once())->method('release');

        $lock = $this->createMock(SourceLock::class);
        $lock->method('tryAcquire')->willReturn($handle);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->anything(),
                $this->callback(static fn ($ctx): bool => ($ctx['source'] ?? null) === 'orders'),
            );

        $storage = $this->createMock(EventStorage::class);
        $storage->expects($this->never())->method('commit');

        $loader = new EventLoader(
            $this->makeRegistry([$source]),
            $storage,
            $lock,
            $this->createMock(SourceRateLimiter::class),
            $logger,
        );
        $loader->run($this->runForOnePass(1));
    }

    #[Test]
    public function skips_commit_when_source_returns_no_events(): void
    {
        $source = $this->makeSource('orders');
        $source->method('fetch')->willReturn([]);

        $storage = $this->createMock(EventStorage::class);
        $storage->method('getCursor')->willReturn(0);
        $storage->expects($this->never())->method('commit');

        $loader = $this->buildLoader([$source], $storage);
        $loader->run($this->runForOnePass(1));
    }

    #[Test]
    public function calls_rate_limiter_and_fetch_in_the_documented_order(): void
    {
        $callOrder = [];

        $source = $this->makeSource('orders');
        $source->method('fetch')->willReturnCallback(function () use (&$callOrder): array {
            $callOrder[] = 'fetch';
            return [];
        });

        $storage = $this->createMock(EventStorage::class);
        $storage->method('getCursor')->willReturnCallback(function () use (&$callOrder): int {
            $callOrder[] = 'getCursor';
            return 0;
        });

        $rateLimiter = $this->createMock(SourceRateLimiter::class);
        $rateLimiter->method('waitForWindow')->willReturnCallback(function () use (&$callOrder): void {
            $callOrder[] = 'waitForWindow';
        });
        $rateLimiter->method('markRequested')->willReturnCallback(function () use (&$callOrder): void {
            $callOrder[] = 'markRequested';
        });

        $loader = $this->buildLoader([$source], $storage, null, $rateLimiter);
        $loader->run($this->runForOnePass(1));

        $this->assertSame(
            ['waitForWindow', 'getCursor', 'markRequested', 'fetch'],
            $callOrder,
            'The loader must wait for the rate window, read the cursor, '
            . 'mark the request, and then fetch. markRequested must be before fetch.',
        );
    }

    #[Test]
    public function visits_every_source_once_per_pass(): void
    {
        $visited = [];
        $sources = [];
        foreach (['source-a', 'source-b', 'source-c'] as $name) {
            $s = $this->createMock(EventSource::class);
            $s->method('name')->willReturn($name);
            $s->method('fetch')->willReturnCallback(function () use (&$visited, $name): array {
                $visited[] = $name;
                return [];
            });
            $sources[] = $s;
        }

        $loader = $this->buildLoader($sources);
        $loader->run($this->runForOnePass(3));

        $this->assertSame(['source-a', 'source-b', 'source-c'], $visited);
    }

    #[Test]
    public function releases_lock_after_a_successful_pass(): void
    {
        $handle = $this->createMock(LockHandle::class);
        $handle->expects($this->once())->method('release');

        $lock = $this->createMock(SourceLock::class);
        $lock->method('tryAcquire')->willReturn($handle);

        $source = $this->makeSource('orders');
        $source->method('fetch')->willReturn([new Event(1, 'x')]);

        $storage = $this->createMock(EventStorage::class);
        $storage->method('getCursor')->willReturn(0);

        $loader = new EventLoader(
            $this->makeRegistry([$source]),
            $storage,
            $lock,
            $this->createMock(SourceRateLimiter::class),
            new NullLogger(),
        );
        $loader->run($this->runForOnePass(1));
    }

    // --- helpers ---

    /**
     * Builds a stub source with the given name.
     */
    private function makeSource(string $name): EventSource&MockObject
    {
        $source = $this->createMock(EventSource::class);
        $source->method('name')->willReturn($name);
        return $source;
    }

    /**
     * Wraps the given sources in a stub registry.
     *
     * @param array<EventSource> $sources
     */
    private function makeRegistry(array $sources): EventSourceRegistry
    {
        $registry = $this->createMock(EventSourceRegistry::class);
        $registry->method('all')->willReturn($sources);
        return $registry;
    }

    /**
     * Builds an EventLoader with stub collaborators for the parts the test
     * does not care about. Each parameter is optional and overrides the stub.
     *
     * @param array<EventSource> $sources
     */
    private function buildLoader(
        array $sources,
        ?EventStorage $storage = null,
        ?SourceLock $lock = null,
        ?SourceRateLimiter $rateLimiter = null,
    ): EventLoader {
        $storage ??= $this->createStub(EventStorage::class);

        if ($lock === null) {
            $handle = $this->createStub(LockHandle::class);
            $lockMock = $this->createMock(SourceLock::class);
            $lockMock->method('tryAcquire')->willReturn($handle);
            $lock = $lockMock;
        }

        $rateLimiter ??= $this->createMock(SourceRateLimiter::class);

        return new EventLoader(
            $this->makeRegistry($sources),
            $storage,
            $lock,
            $rateLimiter,
            new NullLogger(),
        );
    }

    /**
     * Returns a predicate that lets the loader run exactly one full pass.
     *
     * The loader calls the predicate at the top of the while loop and before
     * each source. For N sources, one pass needs (N + 1) true returns. The
     * next call returns false and the loop exits cleanly.
     */
    private function runForOnePass(int $sourceCount): callable
    {
        $checks = 0;
        return static function () use (&$checks, $sourceCount): bool {
            return $checks++ < $sourceCount + 1;
        };
    }
}
