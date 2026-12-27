<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\RetryReview;

use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The round the retry replaces is kept, so the answer tells a fresh round from the one the head already had; the fresh round is null while the head waits for a later tick.
#[Exclude]
final readonly class RetriedHead
{
    public function __construct(
        public string $project,
        public OpenChange $head,
        // Null when the head had no round yet, because a head whose first boot failed was parked without one.
        public ?string $replaced,
        public ?string $fresh = null,
        // Only a head parked for a failed boot, or owed a boot retry without an ask for a review, because its ask lives in the ledger and not on the round's row.
        public bool $bootAsked = false,
    ) {
    }

    public function startedAs(?string $fresh): self
    {
        return clone ($this, ['fresh' => $fresh]);
    }
}
