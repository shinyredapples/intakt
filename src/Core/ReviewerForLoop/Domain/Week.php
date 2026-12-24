<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

use DateInterval;
use DateTimeImmutable;

final readonly class Week
{
    private function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $until,
    ) {
    }

    public static function endingAt(DateTimeImmutable $until): self
    {
        return new self($until->sub(new DateInterval('P7D')), $until);
    }

    // The end is left out, so a moment on the boundary between two weeks is counted in one of them only.
    public function holds(DateTimeImmutable $moment): bool
    {
        return $moment >= $this->from && $this->endsAfter($moment);
    }

    // For what a task gathered in earlier weeks too, so a past week's report stays the same whenever it is run.
    public function endsAfter(DateTimeImmutable $moment): bool
    {
        return $moment < $this->until;
    }
}
