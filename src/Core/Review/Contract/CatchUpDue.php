<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Tier;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class CatchUpDue
{
    public function __construct(
        // The round keeps the task the reviewer gets, so it is named here and not copied.
        public string $round,
        public string $reviewer,
        public string $role,
        public Tier $tier,
        public string $project,
        public string $change,
        public string $reviewedHead,
        // Main right before and right after the landing, because the reviewer gets the change as it merged, and main moves on.
        public string $main,
        public string $landed,
        public DateTimeImmutable $landedAt,
        // Judged at the landing, because the project's list of sensitive paths may change before the vendor has room again.
        public bool $sensitive,
    ) {
    }
}
