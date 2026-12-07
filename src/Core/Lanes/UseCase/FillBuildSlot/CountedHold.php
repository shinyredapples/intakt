<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Contract\OpenPullRequests;

// The count stays with the hold it decided, because the ledger's newest count of the project may by then be another fill's; an unreadable count has none.
final readonly class CountedHold
{
    public function __construct(
        public HeadsInFlightHold $hold,
        public ?OpenPullRequests $counted = null,
    ) {
    }
}
