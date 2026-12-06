<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Watcher\Domain\HeadDecision;

final readonly class HeadsWithoutRound
{
    public function __construct(
        private WatcherLedger $ledger,
        private PendingHeads $pending,
        private MissedCiStarts $missedStarts,
    ) {
    }

    public function record(string $project, HeadDecision $decision): void
    {
        $this->ledger->headDecided($project, $decision);

        if ($decision->waits()) {
            $this->pending->keep($project, $decision);
        }
    }

    public function settled(string $project, HeadDecision $decision): void
    {
        if ($decision->goesBack()) {
            $this->pending->forget($project, $decision->change);

            return;
        }

        // Before the failures are cleared, because a nudge the forge keeps refusing must count toward the hand-over of a failing head.
        $this->missedStarts->handle($project, $decision);
        $this->pending->clearFailures($project, $decision->change);
    }
}
