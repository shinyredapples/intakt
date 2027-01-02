<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ledger\Contract\RecordedEvents;

interface LatestRoundStatus
{
    // The board already holds every review start and CI line in append order, so its cards can share one read.
    public function forBoard(RecordedEvents $events): self;

    // Null for a change no round reviewed, because such a change was never under review and has no status to show.
    public function of(string $project, string $change): ?ReviewStatus;

    // Null unless the round is the change's latest stored round, because a view built from an older ledger snapshot must not show the status of a round it does not hold yet.
    public function ofRound(string $project, string $change, string $round): ?ReviewStatus;
}
