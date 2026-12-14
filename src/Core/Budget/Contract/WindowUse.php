<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class WindowUse
{
    public function __construct(
        public Usage $usage,
        public DateTimeImmutable $takenAt,
        public int $ageInSeconds,
    ) {
    }

    // Counted from the second the reading was taken, never from the clock minus an age, so every check of one reading draws the line at the same second and a reading exactly at the limit still counts.
    public function trustEndsAt(int $seconds): int
    {
        return $this->takenAt->getTimestamp() + $seconds;
    }

    public function trustedAt(DateTimeImmutable $at, int $seconds): bool
    {
        return $at->getTimestamp() <= $this->trustEndsAt($seconds);
    }

    // A weekly reading paces the week only while its named reset is ahead, because the pace is read from the time left to that reset.
    public function pacesAt(DateTimeImmutable $at): bool
    {
        return $this->usage->resetsAt instanceof DateTimeImmutable && $this->usage->resetsAt > $at;
    }
}
