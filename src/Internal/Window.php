<?php

declare(strict_types=1);

namespace Solo\RateLimiter\Internal;

/** @internal */
final class Window
{
    public int $used = 0;
    public \DateTimeImmutable $closesAt;

    public function __construct(\DateTimeImmutable $now, int $seconds)
    {
        $this->renew($now, $seconds);
    }

    public function renew(\DateTimeImmutable $now, int $seconds): void
    {
        $this->closesAt = $now->add(new \DateInterval("PT{$seconds}S"));
    }

    public function resetIn(\DateTimeImmutable $now): int
    {
        // On 32-bit PHP the expiry can be past 2038 even when the remaining duration fits in an int.
        $seconds = PHP_INT_SIZE >= 8
            ? $this->closesAt->getTimestamp() - $now->getTimestamp()
            : (int) ($this->closesAt->format('U') - $now->format('U'));

        return $seconds + ($this->closesAt->format('u') > $now->format('u') ? 1 : 0);
    }
}
