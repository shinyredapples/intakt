<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Merge\Contract\CompletedLandings;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Override;

final readonly class StoredCompletedLandings implements CompletedLandings
{
    public function __construct(
        private LandingAttempts $attempts,
        private LandingTurns $turns,
    ) {
    }

    #[Override]
    public function in(string $project): array
    {
        $landed = $this->attempts->landedIn($project);

        return array_map(
            static fn (LandingAttempt $attempt, string $reviewedHead): ChangeLanded => new ChangeLanded($attempt->project, $attempt->change, $reviewedHead, $attempt->settledAt ?? $attempt->recordedAt),
            $landed,
            $this->turns->reviewedHeadsIn($project, $landed),
        );
    }
}
