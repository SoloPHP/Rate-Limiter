<?php

declare(strict_types=1);

namespace Solo\RateLimiter\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProcessIdTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function configurations(): iterable
    {
        if (function_exists('posix_getpid')) {
            yield 'POSIX fallback' => ['getmypid', 'refunded'];
        }
        yield 'no PID source' => ['getmypid,posix_getpid', 'rejected before charge'];
    }

    #[DataProvider('configurations')]
    public function testDisabledFunctions(string $disabled, string $expected): void
    {
        // disable_functions can only be changed at PHP startup.
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $clock = new Solo\RateLimiter\Tests\Support\FrozenClock();
            $limiter = new Solo\RateLimiter\InMemoryRateLimiter($clock);
            try {
                $hit = $limiter->take('k', 1, 60);
                echo $hit->giveBack() && !$hit->giveBack() ? 'refunded' : 'refund failed';
            } catch (Solo\RateLimiter\Exception\RateLimiterException) {
                $clock->advance(60);
                echo $limiter->purgeExpired() === 0 ? 'rejected before charge' : 'charged';
            }
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-d', "disable_functions={$disabled}", '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors . $output);
        $this->assertSame($expected, $output);
    }
}
