<?php

declare(strict_types=1);

namespace Solo\RateLimiter\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Solo\RateLimiter\Exception\RateLimiterException;
use Solo\RateLimiter\RateLimiter;
use Solo\RateLimiter\RateLimitResult;
use Solo\RateLimiter\RedisRateLimiter;
use Solo\RateLimiter\Tests\RateLimiterContract;

final class RedisRateLimiterTest extends RateLimiterContract
{
    private string $host;
    private int $port;
    private string $prefix;
    private \Redis $redis;

    protected function setUp(): void
    {
        $host = getenv('REDIS_TEST_HOST');
        if ($host === false || $host === '') {
            $this->markTestSkipped('Set REDIS_TEST_HOST and REDIS_TEST_PORT to run the Redis tests');
        }
        if (!extension_loaded('redis')) {
            $this->markTestSkipped('The redis extension is not loaded');
        }

        $this->host = $host;
        $this->port = (int) (getenv('REDIS_TEST_PORT') ?: 6379);
        $this->prefix = 'solo-rate-limiter-test:' . bin2hex(random_bytes(6)) . ':';
        $this->redis = new \Redis();
        $this->redis->connect($this->host, $this->port);
    }

    protected function tearDown(): void
    {
        if (!isset($this->redis)) {
            return;
        }

        $keys = $this->redis->keys($this->prefix . '*');
        if (is_array($keys) && $keys !== []) {
            $this->redis->del($keys);
        }
        $this->redis->close();
    }

    protected function limiter(): RateLimiter
    {
        return new RedisRateLimiter($this->redis, $this->prefix);
    }

    protected function elapse(string $key, int $seconds): void
    {
        $left = $this->redis->ttl($this->prefix . $key) - $seconds;
        if ($left > 0) {
            $this->redis->expire($this->prefix . $key, $left);
        } else {
            $this->redis->del($this->prefix . $key);
        }
    }

    public function testAWindowLivesUnderThePrefix(): void
    {
        $this->limiter()->take('k', 1, 60);

        $stored = $this->redis->get($this->prefix . 'k');
        $this->assertIsString($stored);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}:1$/D', $stored);
        $this->assertSame(60, $this->redis->ttl($this->prefix . 'k'));
    }

    public function testAllOperationsRespectTheRedisClientPrefix(): void
    {
        $limiter = $this->limiter();
        $limiter->take('k', 1, 60);
        $this->redis->setOption(\Redis::OPT_PREFIX, 'client:');
        try {
            $hit = $limiter->take('k', 1, 60);
            $this->assertTrue($hit->accepted);
            $this->assertTrue($hit->giveBack());
            $stored = $this->redis->get($this->prefix . 'k');
            $this->assertIsString($stored);
            $this->assertStringEndsWith(':0', $stored);
            $limiter->clear('k');
            $this->assertFalse($this->redis->get($this->prefix . 'k'));
        } finally {
            $this->redis->del($this->prefix . 'k');
            $this->redis->setOption(\Redis::OPT_PREFIX, '');
        }
        $this->assertFalse($limiter->take('k', 1, 60)->accepted);
    }

    public function testAWindowWithoutAnExpiryGetsOne(): void
    {
        $this->redis->set($this->prefix . 'k', '3');

        $result = $this->limiter()->take('k', 5, 60);
        $this->assertSame(4, $result->used);
        $this->assertSame(60, $result->resetIn);
        $this->assertGreaterThan(0, $this->redis->ttl($this->prefix . 'k'));
    }

    public function testAnExistingIntegerCounterKeepsItsBudgetAndExpiryDuringUpgrade(): void
    {
        $key = $this->prefix . 'k';
        $this->redis->set($key, '3', ['ex' => 45]);
        $limiter = $this->limiter();
        $this->assertFalse($limiter->take('k', 3, 60)->accepted);
        $this->assertSame('3', $this->redis->get($key));

        $hit = $limiter->take('k', 4, 60);
        $this->assertSame(4, $hit->used);
        $this->assertSame(45, $hit->resetIn);
        $this->assertTrue($hit->giveBack());

        $refused = $limiter->take('k', 3, 60);
        $this->assertFalse($refused->accepted);
        $this->assertSame(3, $refused->used);
        $this->assertSame(45, $refused->resetIn);
    }

    public function testAnotherClientCanReplaceTheWindowBeforeARefund(): void
    {
        $other = new \Redis();
        $other->connect($this->host, $this->port);
        $limiter = new RedisRateLimiter($other, $this->prefix);
        $first = $this->limiter()->take('k', 1, 60);
        $limiter->clear('k');
        $second = $limiter->take('k', 1, 60);

        $this->assertFalse($first->giveBack());
        $this->assertFalse($limiter->take('k', 1, 60)->accepted);
        $this->assertTrue($second->giveBack());
    }

    public function testRefundCannotChangeAWindowThatLostItsExpiry(): void
    {
        $hit = $this->limiter()->take('k', 1, 60);
        $key = $this->prefix . 'k';
        $stored = $this->redis->get($key);
        $this->redis->persist($key);

        $this->expectException(RateLimiterException::class);
        try {
            $hit->giveBack();
        } finally {
            $this->assertSame($stored, $this->redis->get($key));
        }
    }

    public function testADamagedWindowRaisesTheLimiterException(): void
    {
        $this->redis->set($this->prefix . 'k', 'not a number');

        $this->expectException(RateLimiterException::class);

        $this->limiter()->take('k', 1, 60);
    }

    public function testAFullWindowWithoutAnExpiryRaisesTheLimiterException(): void
    {
        $this->redis->set($this->prefix . 'k', '3');

        $this->expectException(RateLimiterException::class);

        try {
            $this->limiter()->take('k', 3, 60);
        } finally {
            $this->assertSame('3', $this->redis->get($this->prefix . 'k'));
            $this->assertSame(-1, $this->redis->ttl($this->prefix . 'k'));
        }
    }

    /** @return iterable<string, array{\Closure(RateLimiter, RateLimitResult): mixed}> */
    public static function windowOperations(): iterable
    {
        yield 'fixed' => [static fn (RateLimiter $limiter) => $limiter->take('k', 5, 60)];
        yield 'renewing' => [static fn (RateLimiter $limiter) => $limiter->take('k', 5, 60, renew: true)];
        yield 'full' => [static fn (RateLimiter $limiter) => $limiter->take('k', 1, 60)];
        yield 'refund' => [static fn (RateLimiter $limiter, RateLimitResult $hit) => $hit->giveBack()];
    }

    /** @param \Closure(RateLimiter, RateLimitResult): mixed $operation */
    #[DataProvider('windowOperations')]
    public function testOversizedExpiryIsRejectedBeforeChangingTheCounter(\Closure $operation): void
    {
        $key = $this->prefix . 'k';
        $limiter = $this->limiter();
        $hit = $limiter->take('k', 1, 60);
        $stored = $this->redis->get($key);
        $this->redis->rawCommand('EXPIRE', $key, '2147483700');

        $this->expectException(RateLimiterException::class);
        try {
            $operation($limiter, $hit);
        } finally {
            $this->assertSame($stored, $this->redis->get($key));
            $this->assertGreaterThan(2_147_483_647, $this->redis->ttl($key));
        }
    }

    public function testARefusalRoundsAPartialSecondUp(): void
    {
        $limiter = $this->limiter();
        $limiter->take('k', 1, 60);
        $this->redis->pExpire($this->prefix . 'k', 900);

        $result = $limiter->take('k', 1, 60);

        $this->assertFalse($result->accepted);
        $this->assertSame(1, $result->resetIn);
        $this->assertLessThanOrEqual(900, $this->redis->pttl($this->prefix . 'k'));
    }

    public function testAFixedTakeRoundsUpAndPreservesTheExactExpiry(): void
    {
        $limiter = $this->limiter();
        $limiter->take('k', 3, 60);
        $this->redis->pExpire($this->prefix . 'k', 1900);

        $result = $limiter->take('k', 3, 60);

        $this->assertTrue($result->accepted);
        $this->assertSame(2, $result->resetIn);
        $this->assertLessThanOrEqual(1900, $this->redis->pttl($this->prefix . 'k'));
    }

    /** @return iterable<string, array{string, \Closure(RateLimiter, RateLimitResult): mixed}> */
    public static function damagedCounters(): iterable
    {
        foreach (['-1', '01', '1.5', '2147483648', 'not a number', 'bad:1', str_repeat('a', 32) . ':01'] as $counter) {
            foreach (self::windowOperations() as $name => [$operation]) {
                yield "{$name}: {$counter}" => [$counter, $operation];
            }
        }
    }

    /** @param \Closure(RateLimiter, RateLimitResult): mixed $operation */
    #[DataProvider('damagedCounters')]
    public function testDamagedCountersAreRejectedWithoutMutation(string $counter, \Closure $operation): void
    {
        $limiter = $this->limiter();
        $hit = $limiter->take('k', 1, 60);
        $this->redis->set($this->prefix . 'k', $counter, ['ex' => 60]);
        $this->expectException(RateLimiterException::class);

        try {
            $operation($limiter, $hit);
        } finally {
            $this->assertSame($counter, $this->redis->get($this->prefix . 'k'));
        }
    }

    public function testAnInvalidWindowNeverCreatesAPersistentCounter(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        try {
            $this->limiter()->take('k', 1, PHP_INT_SIZE >= 8 ? PHP_INT_MAX : -1);
        } finally {
            $this->assertFalse($this->redis->get($this->prefix . 'k'));
        }
    }

    public function testConcurrentProcessesNeverTakeMoreThanTheLimit(): void
    {
        $startAt = (string) (microtime(true) + 1.0);
        $processes = [];
        $pipes = [];
        for ($i = 0; $i < 20; $i++) {
            $command = [
                PHP_BINARY,
                dirname(__DIR__) . '/Support/take.php',
                $this->host,
                (string) $this->port,
                $this->prefix,
                $startAt,
            ];
            $processes[$i] = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }

        $taken = 0;
        foreach ($processes as $i => $process) {
            $this->assertIsResource($process);
            $output = (string) stream_get_contents($pipes[$i][1]);
            $errors = (string) stream_get_contents($pipes[$i][2]);
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            $this->assertSame(0, proc_close($process), $errors);
            $taken += (int) $output;
        }

        $this->assertSame(5, $taken);
    }
}
