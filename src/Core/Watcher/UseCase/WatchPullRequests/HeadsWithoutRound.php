<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Watcher\Domain\FailedBoot;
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

    // On every settled head and not only on one that waited, because main may boot, CI may turn red or the review slots may fill since the last look, and each of these ends the wait (issue #6133).
    public function noteWaitForMain(string $project, HeadDecision $decision): void
    {
        if ($decision->waitsForMain()) {
            $this->reviewLane->startWaitForMain($project, $decision->change);

            return;
        }

        $this->reviewLane->endWaitForMain($project, $decision->change);
    }

    public function record(string $project, HeadDecision $decision): void
    {
        if ($decision->isReadAgain()) {
            $this->pending->keepAndRecord($project, $decision, fn () => $this->ledger->headDecided($project, $decision));

            return;
        }

        $this->ledger->headDecided($project, $decision);
    }

    // A failed boot that is not retried goes to the Maintainer with its reason in the same write that parks it, also when a round was already started on the head, because the withdrawal only drops the round's approval and nobody would own the head otherwise. Before the pending row changes, so a failed write leaves the head pending with its failure and the next tick hands it back again. Only while the head is still the pending one, because a listing may have closed the pull request or moved it to a newer head during the boot, and the lane creates a missing entry (issue #5419).
    public function handBackFailedBoot(string $project, HeadDecision $decision): void
    {
        $failed = $decision->failedBoot;

        if ($failed instanceof FailedBoot && !$decision->isReadAgain()) {
            $this->pending->whileStillPending($project, $decision->change, fn () => $this->reviewLane->handBackFailedBoot($project, $decision->change, $failed->reason));
        }
    }

    // Forgotten only when nothing read again can change the answer, because a red head stays queued for the CI rerun that may turn it green.
    public function settled(string $project, HeadDecision $decision): void
    {
        // Before the pending row changes, so a failed write leaves the head pending with its failure and the next tick settles it again. A red head stays due in the lane, whose own look sends it back; a failed boot was already parked by its hand-back, because a lane look would mark its green CI finished again, and one that waits for its retry keeps its place.
        if (in_array($decision->admission, [HeadAdmission::Red, HeadAdmission::CiCancelled], true)) {
            $this->reviewLane->clearFinishedMarkOfRedHead($project, $decision->change->id, $decision->change->head);
        }

        if ($decision->goesBack() && !$decision->isReadAgain()) {
            $this->pending->forget($project, $decision->change);

            return;
        }

        $this->pending->clearFailures($project, $decision->change);
    }
}
