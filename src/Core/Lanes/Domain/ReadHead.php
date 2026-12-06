<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;

// No pending moment means finished CI, because a pending head always has the moment its wait started.
final readonly class ReadHead
{
    private function __construct(
        public ReviewLaneHead $head,
        public ?DateTimeImmutable $pendingSince,
    ) {
    }

    public static function finished(ReviewLaneHead $head): self
    {
        return new self($head, null);
    }

    // The first pending read starts the wait, so a head keeps the moment it was first seen pending across every later read.
    public static function pending(ReviewLaneHead $head, DateTimeImmutable $now): self
    {
        return new self($head, $head->pendingSince ?? $now);
    }

    public function hasFinishedCi(): bool
    {
        return !$this->pendingSince instanceof DateTimeImmutable;
    }
}
