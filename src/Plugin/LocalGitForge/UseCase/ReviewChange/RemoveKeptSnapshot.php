<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

use Intakt\Core\Review\Contract\RoundJudged;
use Intakt\Core\Review\Contract\RoundLeftUnjudged;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

// Removes the snapshot a round kept once the round is judged or its judging failed for good, because nothing reads it after that and every start, and a demo that stopped waiting, keeps one.
#[AsEventListener]
final readonly class RemoveKeptSnapshot
{
    public function __construct(private KeptSnapshots $snapshots)
    {
    }

    public function __invoke(RoundJudged $judged): void
    {
        $this->snapshots->remove($judged->roundId, $judged->checkoutRoot);
    }

    #[AsEventListener]
    public function afterFailedJudging(RoundLeftUnjudged $unjudged): void
    {
        $this->snapshots->remove($unjudged->roundId, $unjudged->checkoutRoot);
    }
}
