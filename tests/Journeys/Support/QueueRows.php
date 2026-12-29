<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

// Counts only, because a failure text ends up in public CI logs and must hold no message.
final readonly class QueueRows
{
    public function __construct(public int $delivered, public int $available, public int $future)
    {
    }

    public function areNone(): bool
    {
        return 0 === $this->delivered + $this->available + $this->future;
    }
}
