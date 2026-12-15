<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

// A ledger line beside the stored owner findings, because the watcher counts an owner approval only after the publication it settles, and only the ledger's append order tells two moments of one second apart (WatchedHeads::ownerFindingsOpenAt()).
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
