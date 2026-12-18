# Solo Rate Limiter

Limit requests per key with fixed or renewable windows. Use Redis across PHP processes or the in-memory implementation in tests and single-process tools.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/solophp/rate-limiter.svg)](https://packagist.org/packages/solophp/rate-limiter)
[![PHP Version](https://img.shields.io/badge/PHP-8.3%2B-8892BF.svg)](https://php.net/)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

## Features

- **Atomic decisions** — a single Redis Lua script checks the limit and counts the hit. Only one concurrent request can take the last available hit.
- **Predictable expiry** — a refused request leaves both the count and the expiry unchanged. `resetIn` rounds up to whole seconds for `Retry-After`.
- **One refund per hit** — `$result->giveBack()` releases only the hit that produced the result. A late refund cannot affect a new window.
- **Testable timing** — both implementations pass the same contract tests. Inject a PSR-20 clock into `InMemoryRateLimiter` to control time.

## Installation

```sh
composer require "solophp/rate-limiter:^2.0"
```

- PHP 8.3+ with `getmypid()` or `posix_getpid()`. If both are unavailable, `take()` throws `RateLimiterException` before charging a hit.
- For `RedisRateLimiter`, use Redis 6.0+ and the `redis` PHP extension (phpredis). Pass a connected `Redis` client outside a transaction or pipeline.

**[Upgrading from 1.x](#upgrading-from-1x)** — update all processes sharing a Redis prefix together. Version 1 cannot read counters written by version 2.

## Limit an API request

```php
use Solo\RateLimiter\RedisRateLimiter;

require 'vendor/autoload.php';

$redis = new Redis();
$redis->connect('127.0.0.1', 6379);
$limiter = new RedisRateLimiter($redis, 'app:limit:');

$result = $limiter->take('api:' . $_SERVER['REMOTE_ADDR'], limit: 100, windowSeconds: 60);

if (!$result->accepted) {
    http_response_code(429);
    header('Retry-After: ' . $result->resetIn);
    return;
}

$remaining = 100 - $result->used;
```

`used` includes the accepted hit. A live window with 200 ms left reports `resetIn = 1`. Behind a reverse proxy, use the client IP resolved by your application's trusted proxy configuration.

## Choose when the window expires

| Mode | When hits arrive at 0 s and 20 s in a 60 s window |
|---|---|
| Fixed (default) | Both hits expire at 60 s, measured from the first hit. |
| Renewable (`renew: true`) | Both hits expire at 80 s, measured from the last accepted hit. |

All hits in a window expire together. For a login lockout, count each attempt before checking the password and clear the window after a successful login. Use the same address normalization as your login system and apply the limit to unknown addresses too.

```php
$key = 'login:' . hash('sha256', $normalizedEmail);
$attempt = $limiter->take($key, limit: 10, windowSeconds: 900, renew: true);
if (!$attempt->accepted) {
    throw new TooManyAttempts(retryAfter: $attempt->resetIn);
}
if (!$auth->verifyCredentials($normalizedEmail, $password)) {
    throw new InvalidCredentials();
}
$limiter->clear($key);
```

## Refund a hit

Take the hit before starting work so concurrent requests share the same budget. For example, an endpoint can refund requests that fail validation.

```php
$hit = $limiter->take($key, limit: 10, windowSeconds: 3600);
if (!$hit->accepted) {
    throw new TooManyAttempts(retryAfter: $hit->resetIn);
}

$response = $handler->handle($request);
if ($response->getStatusCode() === 422) {
    $hit->giveBack();
}
```

The first refund releases one hit if the original window is still open. Renewal keeps the same window. A refund preserves its expiry even when the count reaches zero. Expiry and `clear()` invalidate all outstanding refunds for that window.

Discarding the result leaves the hit charged. If you also refund when the handler throws, catch `RateLimiterException` from `giveBack()` separately so a Redis failure cannot mask the original exception.

## API

| Method | Behavior |
|---|---|
| `take(string $key, int $limit, int $windowSeconds, bool $renew = false): RateLimitResult` | Compares the current count to the supplied limit. The duration applies when a window opens or an accepted hit renews it. |
| `clear(string $key): void` | Deletes the current window. The next accepted hit opens a fresh one. |
| `RateLimitResult::giveBack(): bool` | Returns `true` when it releases this hit. Returns `false` for a refusal, a repeated call, a closed window or a call from a forked child process. |

`$limit` and `$windowSeconds` each accept integers from `1` to `2_147_483_647`. Both implementations throw `InvalidArgumentException` for values outside this range, before changing the window.

The read-only fields `accepted`, `used` and `resetIn` describe the original decision. A refund leaves them unchanged. An accepted result holds a one-shot callback to its limiter. A store failure during a refund raises `RateLimiterException` and consumes the callback, since the server may already have applied the change.

## Upgrading from 1.x

1. Replace `$limiter->giveBack($key)` with `$hit->giveBack()`, where `$hit` is the result of the corresponding `take()`. The signatures of `take()` and `clear()` are unchanged.
2. Keep the result in the request and process that took the hit. Results cannot be cloned. If you need to serialize or queue a decision, copy its three public fields.
3. Check that Redis supports `SET KEEPTTL` (Redis 6.0+) and that PHP can read the process ID. Stop old workers before starting version 2 on the same prefix.

Version 2 reads integer counters from 1.x and upgrades each one on the next accepted hit, preserving its count and expiry under the usual window rules. **Version 1 cannot read the new format.** If both versions must run concurrently, use separate prefixes. Each prefix has an independent budget.

Custom implementations of `RateLimiter` can pass a fourth argument to `RateLimitResult`, a `Closure(): bool` that releases one hit only if the original window is still active. Without a callback, `giveBack()` returns `false`.

## Storage and failures

`RedisRateLimiter` stores one expiring string at `$prefix . $key`. It contains a random 128-bit window ID and the count. Storage per key stays constant regardless of the number of hits. If the client sets `Redis::OPT_PREFIX`, phpredis prepends it to that name. Use a dedicated prefix for these counters.

Each operation makes at most one round trip. `take()` and a live refund each run one atomic Lua script. `clear()` sends `DEL` directly. Use a connection outside `MULTI` and pipelines so each operation gets an immediate reply.

If an existing counter has lost its expiry, an accepted hit restores it using `$windowSeconds`. A take at capacity or a refund against that window raises `Solo\RateLimiter\Exception\RateLimiterException`. A malformed counter or a remaining lifetime above `2_147_483_647` seconds raises the same exception before the script changes the key.

Redis command failures and unexpected replies also raise `RateLimiterException`. If phpredis throws `RedisException`, it is available via `getPrevious()`. The caller decides how its endpoint handles a store outage.

`InMemoryRateLimiter` keeps state per instance and periodically releases expired keys. A long-running worker can call `purgeExpired()` to release them immediately and get the number removed. Inject a PSR-20 clock to control expiry in tests.

```php
use Solo\RateLimiter\InMemoryRateLimiter;

$limiter = new InMemoryRateLimiter(); // Or pass a PSR-20 clock.
$hit = $limiter->take('export', limit: 1, windowSeconds: 60);
$hit->giveBack(); // true
$hit->giveBack(); // false
```

## Development

Run the full suite, including Redis and the concurrent-process test, with Docker Compose.

```sh
docker compose -f compose.test.yaml --profile test run --build --rm tests
docker compose -f compose.test.yaml --profile test down --volumes
```

With a local PHP installation, `composer test` validates the package, checks PSR-12, runs PHPStan at maximum level and runs the unit suite. Redis adapter unit tests require the `redis` extension. To run the integration suite, point it at a disposable Redis server.

```sh
composer install
composer test
REDIS_TEST_HOST=127.0.0.1 REDIS_TEST_PORT=6379 composer test-integration
```

## License

MIT. See [LICENSE](LICENSE) and the [changelog](CHANGELOG.md).
