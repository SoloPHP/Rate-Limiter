<?php

declare(strict_types=1);

namespace Solo\RateLimiter;

use Solo\RateLimiter\Exception\RateLimiterException;
use Solo\RateLimiter\Internal\ProcessId;

final class RateLimitResult
{
    private readonly ?int $ownerPid;

    /**
     * @param bool $accepted whether the hit was taken
     * @param int  $used     hits counted in the window, this one included when it was taken
     * @param int  $resetIn  seconds until the window closes, rounded up (at least 1 for a live window)
     * @param (\Closure(): bool)|null $refund releases this hit in its original window
     */
    public function __construct(
        public readonly bool $accepted,
        public readonly int $used,
        public readonly int $resetIn,
        private ?\Closure $refund = null,
    ) {
        // A fork copies the callback along with its unused state.
        $this->ownerPid = $refund === null ? null : ProcessId::current();
    }

    /**
     * Return true only when this call released the hit. The result fields remain a snapshot.
     *
     * @throws RateLimiterException when the store fails
     */
    public function giveBack(): bool
    {
        if (!$this->accepted || $this->refund === null || $this->ownerPid !== ProcessId::current()) {
            return false;
        }

        // Consume before I/O. If the reply is lost, retrying could release someone else's hit.
        $refund = $this->refund;
        $this->refund = null;

        return $refund();
    }

    private function __clone()
    {
    }
}
