<?php

declare(strict_types=1);

namespace Solo\RateLimiter\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Solo\RateLimiter\Exception\RateLimiterException;
use Solo\RateLimiter\RateLimiter;
use Solo\RateLimiter\RedisRateLimiter;

final class RedisRateLimiterFailureTest extends TestCase
{
    private const string ID = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        if (!extension_loaded('redis')) {
            $this->markTestSkipped('The redis extension is not loaded');
        }
    }

    /** @return iterable<string, array{\Closure(RateLimiter): mixed, 'eval'|'del'}> */
    public static function operations(): iterable
    {
        yield 'take' => [static fn (RateLimiter $limiter) => $limiter->take('k', 1, 60), 'eval'];
        yield 'clear' => [static fn (RateLimiter $limiter) => $limiter->clear('k'), 'del'];
    }

    /**
     * @param \Closure(RateLimiter): mixed $operation
     * @param 'eval'|'del' $command
     */
    #[DataProvider('operations')]
    public function testRedisExceptionsPreserveTheirCause(\Closure $operation, string $command): void
    {
        $redis = $this->redis();
        $cause = new \RedisException('Connection lost');
        $redis->expects($this->once())->method($command)->willThrowException($cause);

        try {
            $operation(new RedisRateLimiter($redis, 'test:'));
            $this->fail('A Redis error must raise the limiter exception');
        } catch (RateLimiterException $e) {
            $this->assertSame($cause, $e->getPrevious());
        }
    }

    public function testAFailedScriptReportsTheRedisError(): void
    {
        $redis = $this->redis();
        $redis->expects($this->once())->method('eval')->willReturn(false);
        $redis->method('getLastError')->willReturn('NOPERM');

        $this->expectException(RateLimiterException::class);
        $this->expectExceptionMessage('NOPERM');

        (new RedisRateLimiter($redis, 'test:'))->take('k', 1, 60);
    }

    public function testAFailedDeleteIsDistinctFromAMissingKey(): void
    {
        $redis = $this->redis();
        $redis->expects($this->once())->method('del')->with('test:k')->willReturn(false);
        $redis->method('getLastError')->willReturn('NOPERM');

        $this->expectException(RateLimiterException::class);
        $this->expectExceptionMessage('NOPERM');

        (new RedisRateLimiter($redis, 'test:'))->clear('k');
    }

    public function testAnExceptionMessageDoesNotIncludeTheCallerKey(): void
    {
        $redis = $this->redis();
        $redis->expects($this->once())->method('eval')->willThrowException(new \RedisException('Connection lost'));

        try {
            (new RedisRateLimiter($redis, 'test:'))->take('user@example.com', 1, 60);
            $this->fail('A Redis error must raise the limiter exception');
        } catch (RateLimiterException $e) {
            $this->assertStringNotContainsString('user@example.com', $e->getMessage());
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedReplies(): iterable
    {
        yield 'failed script' => [false];
        yield 'no reply' => [null];
        yield 'missing fields' => [[self::ID, 1]];
        yield 'extra fields' => [[self::ID, 1, 60, 0]];
        yield 'associative fields' => [['accepted' => 1, 'used' => 1, 'resetIn' => 60]];
        yield 'invalid window id' => [['bad', 1, 60]];
        yield 'non-string window id' => [[2, 1, 60]];
        yield 'negative count' => [[self::ID, -1, 60]];
        yield 'empty count' => [[self::ID, 0, 60]];
        yield 'accepted over limit' => [[self::ID, 3, 60]];
        yield 'refused below limit' => [['', 1, 60]];
        yield 'no expiry' => [['', 2, -1]];
        yield 'zero expiry' => [['', 2, 0]];
        yield 'non-integer count' => [[self::ID, '1', 60]];
        yield 'non-integer expiry' => [[self::ID, 1, '60']];
        if (PHP_INT_SIZE >= 8) {
            yield 'oversized count' => [['', 2_147_483_648, 60]];
            yield 'oversized expiry' => [[self::ID, 1, 2_147_483_648]];
        }
    }

    #[DataProvider('malformedReplies')]
    public function testTakeRejectsMalformedReplies(mixed $reply): void
    {
        $redis = $this->redis();
        $redis->expects($this->once())->method('eval')->willReturn($reply);

        $this->expectException(RateLimiterException::class);

        (new RedisRateLimiter($redis, 'test:'))->take('k', 2, 60);
    }

    public function testGiveBackRejectsAnUnexpectedReply(): void
    {
        $redis = $this->redis();
        $redis->expects($this->exactly(2))->method('eval')->willReturn([self::ID, 1, 60], [1]);
        $hit = (new RedisRateLimiter($redis, 'test:'))->take('k', 1, 60);

        $this->expectException(RateLimiterException::class);
        $hit->giveBack();
    }

    public function testALostRefundReplyCannotCauseASecondDecrement(): void
    {
        $redis = $this->redis();
        $cause = new \RedisException('Connection lost');
        $redis->expects($this->exactly(2))->method('eval')->willReturnOnConsecutiveCalls(
            [self::ID, 1, 60],
            $this->throwException($cause),
        );
        $hit = (new RedisRateLimiter($redis, 'test:'))->take('k', 1, 60);

        try {
            $hit->giveBack();
            $this->fail('The failed refund must report the connection error.');
        } catch (RateLimiterException $e) {
            $this->assertSame($cause, $e->getPrevious());
        }
        $this->assertFalse($hit->giveBack());
    }

    #[DataProvider('queuedModes')]
    public function testRefundChecksTheConnectionModeAgain(string $mode): void
    {
        $redis = $this->createMock(\Redis::class);
        $queued = $mode === 'transaction' ? \Redis::MULTI : \Redis::PIPELINE;
        $redis->method('getMode')->willReturn(\Redis::ATOMIC, $queued);
        $redis->expects($this->once())->method('eval')->willReturn([self::ID, 1, 60]);
        $hit = (new RedisRateLimiter($redis, 'test:'))->take('k', 1, 60);

        $this->expectException(RateLimiterException::class);
        $hit->giveBack();
    }

    /** @return iterable<string, array{string}> */
    public static function queuedModes(): iterable
    {
        yield 'transaction' => ['transaction'];
        yield 'pipeline' => ['pipeline'];
    }

    public function testClearRejectsAnUnexpectedDeleteCount(): void
    {
        $redis = $this->redis();
        $redis->expects($this->once())->method('del')->willReturn(2);

        $this->expectException(RateLimiterException::class);

        (new RedisRateLimiter($redis, 'test:'))->clear('k');
    }

    /** @return iterable<string, array{\Closure(RateLimiter): mixed, string}> */
    public static function queuedOperations(): iterable
    {
        foreach (self::queuedModes() as [$mode]) {
            foreach (self::operations() as $name => [$operation]) {
                yield "{$mode}: {$name}" => [$operation, $mode];
            }
        }
    }

    /** @param \Closure(RateLimiter): mixed $operation */
    #[DataProvider('queuedOperations')]
    public function testQueuedClientsAreRejectedBeforeSendingACommand(\Closure $operation, string $mode): void
    {
        $redis = $this->redis($mode === 'transaction' ? \Redis::MULTI : \Redis::PIPELINE);
        $redis->expects($this->never())->method('eval');
        $redis->expects($this->never())->method('del');

        $this->expectException(RateLimiterException::class);

        $operation(new RedisRateLimiter($redis, 'test:'));
    }

    private function redis(int $mode = \Redis::ATOMIC): \Redis&MockObject
    {
        $redis = $this->createMock(\Redis::class);
        $redis->method('getMode')->willReturn($mode);

        return $redis;
    }
}
