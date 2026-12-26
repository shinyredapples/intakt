<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

// A ledger line beside the stored owner findings, because the head's newest publication decides which round's findings are open, and an approval an earlier release recorded settles only a round published before it; only the ledger's append order tells two moments of one second apart (WatchedHeads::ownerFindingsOpenAt()).
final readonly class OwnerFindingsPublished
{
    public function __construct(
        public string $round,
        public string $project,
        public string $change,
        public string $head,
        public string $findings,
    ) {
    }
}
