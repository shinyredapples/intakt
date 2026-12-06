<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use DateTimeImmutable;

// Measured from the moment the head was first queued, because a head's CI is read again every minute and the age of the wait must not restart with a read.
final readonly class CiWait
{
    public function __construct(
        private DateTimeImmutable $since,
        private ?DateTimeImmutable $nudgedAt,
        private DateTimeImmutable $now,
    ) {
    }

    public function hasLastedAtLeast(int $seconds): bool
    {
        return $this->since->modify(sprintf('+%d seconds', $seconds)) <= $this->now;
    }

    // Counted from the nudge once there is one, because the nudge gets its own time to start a run.
    public function hasHadNoRunFor(int $seconds): bool
    {
        return ($this->nudgedAt ?? $this->since)->modify(sprintf('+%d seconds', $seconds)) <= $this->now;
    }

    public function wasNudged(): bool
    {
        return $this->nudgedAt instanceof DateTimeImmutable;
    }
}
