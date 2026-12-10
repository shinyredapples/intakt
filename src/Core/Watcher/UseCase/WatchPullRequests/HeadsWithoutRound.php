<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;

final readonly class HeadsWithoutRound
{
    public function __construct(
        private WatcherLedger $ledger,
        private PendingHeads $pending,
        private ReviewLaneQueue $reviewLane,
    ) {
    }

    public function record(string $project, HeadDecision $decision): void
    {
        $this->ledger->headDecided($project, $decision);

        if (HeadAdmission::Pending === $decision->admission) {
            $this->pending->keep($project, $decision);
        }
    }

    public function settled(string $project, HeadDecision $decision): void
    {
        if ($decision->goesBack()) {
            // Before the pending row goes, so a failed write leaves the head pending and the next tick settles it again.
            $this->reviewLane->clearFinishedMark($project, $decision->change->id, $decision->change->head);
            $this->pending->forget($project, $decision->change);

            return;
        }

        $this->pending->clearFailures($project, $decision->change);
    }
}
