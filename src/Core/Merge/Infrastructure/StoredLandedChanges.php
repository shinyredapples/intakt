<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Merge\Contract\LandedChanges;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Intakt\Core\Review\Contract\ChangeAddress;
use Override;

final readonly class StoredLandedChanges implements LandedChanges
{
    public function __construct(
        private LandingAttempts $attempts,
        private LandingTurns $turns,
    ) {
    }

    #[Override]
    public function of(string $project, string $change): array
    {
        $ofChange = array_filter(
            $this->attempts->landedIn($project),
            static fn (LandingAttempt $attempt): bool => ChangeAddress::sameChange($attempt->change, $change),
        );

        return array_values(array_map(
            fn (LandingAttempt $attempt): ChangeLanded => new ChangeLanded($attempt->project, $attempt->change, $this->turns->reviewedHeadOf($attempt), $attempt->settledAt ?? $attempt->recordedAt),
            $ofChange,
        ));
    }
}
