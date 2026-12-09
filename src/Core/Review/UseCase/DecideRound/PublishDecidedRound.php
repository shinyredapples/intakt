<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\DecideRound;

use Intakt\Core\Review\Contract\RoundDecided;
use Intakt\Core\Review\UseCase\RunReviewRound\LiveRoundProgress;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Uid\Uuid;

// After the verdict step's record is committed, so the progress read under the publication lock already shows the round decided.
#[AsEventListener]
final readonly class PublishDecidedRound
{
    public function __construct(
        private LiveRoundProgress $progress,
    ) {
    }

    public function __invoke(RoundDecided $decided): void
    {
        $this->progress->publishLatest(Uuid::fromString($decided->roundId));
    }
}
