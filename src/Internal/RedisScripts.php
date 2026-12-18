<?php

declare(strict_types=1);

namespace Solo\RateLimiter\Internal;

/** @internal */
final class RedisScripts
{
    // The window ID and count share one key and one expiry. An untagged integer is a 1.x
    // counter and acquires its ID on the next accepted take.
    private const string WINDOW = 'local max = ' . Arguments::MAX_VALUE . "\n" . <<<'LUA'
        local key = KEYS[1]
        local stored = redis.call('GET', key)
        local used, ttl = 0, -2
        local id
        if stored then
            if string.find(stored, ':', 1, true) then
                id, stored = string.match(stored, '^([0-9a-f]+):(%d+)$')
                if not id or #id ~= 32 then
                    return redis.error_reply('Invalid rate limit window')
                end
            end
            used = tonumber(stored)
            if not string.match(stored, '^%d+$') or used > max or tostring(used) ~= stored then
                return redis.error_reply('Invalid rate limit counter')
            end
            ttl = redis.call('PTTL', key)
            if ttl > max * 1000 then
                return redis.error_reply('Invalid rate limit expiry')
            end
        end

        LUA;

    public const string TAKE = self::WINDOW . <<<'LUA'
        local resetIn = math.max(1, math.ceil(ttl / 1000))
        if used >= tonumber(ARGV[1]) then
            if ttl < 0 then
                return redis.error_reply('Rate limit window has no expiry')
            end
            return {'', used, resetIn}
        end

        id = id or ARGV[4]
        used = used + 1
        local value = id .. ':' .. used
        if ttl < 0 or ARGV[3] == '1' then
            redis.call('SET', key, value, 'EX', ARGV[2])
            resetIn = tonumber(ARGV[2])
        else
            redis.call('SET', key, value, 'KEEPTTL')
        end
        return {id, used, resetIn}
        LUA;

    public const string GIVE_BACK = self::WINDOW . <<<'LUA'
        if id ~= ARGV[1] or used == 0 then
            return 0
        end
        if ttl == -1 then
            return redis.error_reply('Rate limit window has no expiry')
        end
        redis.call('SET', key, id .. ':' .. (used - 1), 'KEEPTTL')
        return 1
        LUA;
}
