<?php

declare(strict_types=1);

namespace Solo\RateLimiter;

use Psr\Clock\ClockInterface;
use Solo\RateLimiter\Internal\Arguments;
use Solo\RateLimiter\Internal\ProcessId;
use Solo\RateLimiter\Internal\SystemClock;
use Solo\RateLimiter\Internal\Window;

/**
 * Windows in this object's memory, for tests and single-process tools. The contract is the one
 * RedisRateLimiter keeps; the clock decides when a window closes.
 */
final class InMemoryRateLimiter implements RateLimiter
{
    private const int MIN_PURGE_INTERVAL = 100;

    /** @var array<string, Window> */
    private array $windows = [];

    private int $operationsUntilPurge = self::MIN_PURGE_INTERVAL;

    private readonly ClockInterface $clock;

    public function __construct(?ClockInterface $clock = null)
    {
        $this->clock = $clock ?? new SystemClock();
    }

    public function __clone(): void
    {
        foreach ($this->windows as $key => $window) {
            $this->windows[$key] = clone $window;
        }
    }

    #[\Override]
    public function take(string $key, int $limit, int $windowSeconds, bool $renew = false): RateLimitResult
    {
        Arguments::validate($limit, $windowSeconds);
        ProcessId::ensureAvailable();

        $now = $this->clock->now();
        $window = $this->open($key, $now);

        if ($window !== null && $window->used >= $limit) {
            return new RateLimitResult(false, $window->used, $window->resetIn($now));
        }

        $resetIn = $windowSeconds;
        if ($window === null) {
            $window = new Window($now, $windowSeconds);
            $this->windows[$key] = $window;
        } elseif ($renew) {
            $window->renew($now, $windowSeconds);
        } else {
            $resetIn = $window->resetIn($now);
        }
        $window->used++;

        return new RateLimitResult(true, $window->used, $resetIn, fn () => $this->refund($key, $window));
    }

    private function refund(string $key, Window $window): bool
    {
        if ($this->open($key, $this->clock->now()) !== $window || $window->used === 0) {
            return false;
        }

        $window->used--;

        return true;
    }

    #[\Override]
    public function clear(string $key): void
    {
        unset($this->windows[$key]);
    }

    /**
     * Remove expired windows and return the number removed. take() and refunds also sweep periodically.
     */
    public function purgeExpired(): int
    {
        return $this->removeExpired($this->clock->now());
    }

    private function open(string $key, \DateTimeImmutable $now): ?Window
    {
        if (--$this->operationsUntilPurge === 0) {
            $this->removeExpired($now);
        }

        $window = $this->windows[$key] ?? null;

        if ($window !== null && $window->closesAt <= $now) {
            unset($this->windows[$key]);

            return null;
        }

        return $window;
    }

    private function removeExpired(\DateTimeImmutable $now): int
    {
        $removed = 0;
        foreach ($this->windows as $key => $window) {
            if ($window->closesAt <= $now) {
                unset($this->windows[$key]);
                $removed++;
            }
        }

        // Space full scans by the number of live windows so the amortized cost per call stays constant.
        $this->operationsUntilPurge = max(self::MIN_PURGE_INTERVAL, count($this->windows));

        return $removed;
    }
}
