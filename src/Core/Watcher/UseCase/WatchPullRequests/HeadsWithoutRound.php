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
        if ($decision->isReadAgain()) {
            $this->pending->keepAndRecord($project, $decision, fn () => $this->ledger->headDecided($project, $decision));

            return;
        }

        $this->ledger->headDecided($project, $decision);
    }

    // Forgotten only when nothing read again can change the answer, because a red head stays queued for the CI rerun that may turn it green.
    public function settled(string $project, HeadDecision $decision): void
    {
        // Before the pending row changes, so a failed write leaves the head pending with its failure and the next tick settles it again. A red or cancelled head stays due in the lane, whose own look sends it back; a failed boot has green CI, which a lane look would mark finished again.
        if (in_array($decision->admission, [HeadAdmission::Red, HeadAdmission::CiCancelled], true)) {
            $this->reviewLane->clearFinishedMarkOfRedHead($project, $decision->change->id, $decision->change->head);
        } elseif ($decision->goesBack()) {
            $this->reviewLane->clearFinishedMark($project, $decision->change->id, $decision->change->head);
        }

        if ($decision->goesBack() && !$decision->isReadAgain()) {
            $this->pending->forget($project, $decision->change);

            return;
        }

        $this->pending->clearFailures($project, $decision->change);
    }
}
