<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// With its attempt, because a rerun keeps the run's id on the forge, so only the attempt tells a second failure from a late read of the first.
final readonly class FailedCiRun
{
    public function __construct(
        public string $id,
        public int $attempt,
    ) {
    }

    public function equals(self $other): bool
    {
        return $this->id === $other->id && $this->attempt === $other->attempt;
    }
}
