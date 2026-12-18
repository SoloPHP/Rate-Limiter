<?php

declare(strict_types=1);

namespace Solo\RateLimiter;

use Solo\RateLimiter\Exception\RateLimiterException;
use Solo\RateLimiter\Internal\Arguments;
use Solo\RateLimiter\Internal\ProcessId;
use Solo\RateLimiter\Internal\RedisScripts;

/**
 * Windows in Redis through phpredis. Each operation is atomic, so concurrent processes never take
 * the same last hit. A key's window lives at `$prefix . $key` and expires with the window.
 */
final readonly class RedisRateLimiter implements RateLimiter
{
    public function __construct(private \Redis $redis, private string $prefix)
    {
    }

    #[\Override]
    public function take(string $key, int $limit, int $windowSeconds, bool $renew = false): RateLimitResult
    {
        Arguments::validate($limit, $windowSeconds);
        ProcessId::ensureAvailable();

        $reply = $this->execute(
            'take',
            $key,
            fn (string $k) => $this->redis->eval(
                RedisScripts::TAKE,
                [$k, $limit, $windowSeconds, (int) $renew, bin2hex(random_bytes(16))],
                1,
            ),
        );

        return $this->result($key, $reply, $limit);
    }

    private function refund(string $key, string $id): bool
    {
        $reply = $this->execute(
            'giveBack',
            $key,
            fn (string $k) => $this->redis->eval(RedisScripts::GIVE_BACK, [$k, $id], 1),
        );
        if ($reply !== 0 && $reply !== 1) {
            throw new RateLimiterException('Unexpected reply from the refund script');
        }

        return $reply === 1;
    }

    #[\Override]
    public function clear(string $key): void
    {
        $deleted = $this->execute('clear', $key, $this->redis->del(...));
        if ($deleted !== 0 && $deleted !== 1) {
            throw new RateLimiterException('Unexpected reply from Redis DEL');
        }
    }

    private function result(string $key, mixed $reply, int $limit): RateLimitResult
    {
        if (!is_array($reply) || !array_is_list($reply) || count($reply) !== 3) {
            throw new RateLimiterException('Unexpected reply from the rate limit script');
        }

        [$id, $used, $resetIn] = $reply;
        $accepted = $id !== '';
        if (
            !is_string($id) || ($accepted && !preg_match('/^[0-9a-f]{32}$/D', $id))
            || !is_int($used) || !Arguments::inRange($used)
            || !is_int($resetIn) || !Arguments::inRange($resetIn)
            || ($accepted ? $used > $limit : $used < $limit)
        ) {
            throw new RateLimiterException('Invalid values from the rate limit script');
        }

        return new RateLimitResult($accepted, $used, $resetIn, $accepted ? fn () => $this->refund($key, $id) : null);
    }

    /** @param \Closure(string): mixed $command */
    private function execute(string $operation, string $key, \Closure $command): mixed
    {
        try {
            if ($this->redis->getMode() !== \Redis::ATOMIC) {
                throw new RateLimiterException('The Redis connection must not be in a transaction or pipeline');
            }
            $reply = $command($this->prefix . $key);
            if ($reply === false) {
                $error = $this->redis->getLastError() ?? 'no error reported';
                throw new RateLimiterException("Redis failed during {$operation}: {$error}");
            }

            return $reply;
        } catch (\RedisException $e) {
            throw new RateLimiterException("Redis failed during {$operation}: {$e->getMessage()}", 0, $e);
        }
    }
}
