<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class CatchUpRunRequested
{
    public function __construct(
        public string $round,
        public string $reviewer,
        // The run whose failure it answers, because it allows the one run after that failure and must not count for a later one.
        public string $failedRun,
    ) {
    }
}
