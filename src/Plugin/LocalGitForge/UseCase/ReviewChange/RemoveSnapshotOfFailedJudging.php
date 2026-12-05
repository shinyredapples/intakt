<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

use Intakt\Core\Review\Contract\RoundJudgingFailed;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

// Beside RemoveKeptSnapshot, because a round whose judging failed for good is never judged, so the demo's kept snapshot would otherwise stay behind after every such round.
#[AsEventListener]
final readonly class RemoveSnapshotOfFailedJudging
{
    public function __construct(private KeptSnapshots $snapshots)
    {
    }

    public function __invoke(RoundJudgingFailed $failed): void
    {
        $this->snapshots->remove($failed->roundId, $failed->checkoutRoot);
    }
}
