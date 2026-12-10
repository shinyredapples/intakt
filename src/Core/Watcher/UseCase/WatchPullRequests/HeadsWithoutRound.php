<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Watcher\Domain\HeadDecision;

final readonly class HeadsWithoutRound
{
    public function __construct(
        private WatcherLedger $ledger,
        private PendingHeads $pending,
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
        if ($decision->goesBack() && !$decision->isReadAgain()) {
            $this->pending->forget($project, $decision->change);

            return;
        }

        $this->pending->clearFailures($project, $decision->change);
    }
}
