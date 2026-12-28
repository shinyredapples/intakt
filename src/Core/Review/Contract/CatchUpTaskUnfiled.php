<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A failed try to file the task of a rejection that is an hour old, on record because the next try waits an hour from it and the owner is told its reason. It settles nothing.
#[Exclude]
final readonly class CatchUpTaskUnfiled
{
    public function __construct(
        public string $round,
        public string $reviewer,
        // The run whose rejection has no task, because a later run of the same catch-up can reject again.
        public string $run,
        public string $reason,
        public DateTimeImmutable $triedAt,
    ) {
    }

    public static function of(CatchUpEnded $rejection, string $reason, DateTimeImmutable $triedAt): self
    {
        return new self($rejection->round, $rejection->reviewer, $rejection->run, $reason, $triedAt);
    }
}
