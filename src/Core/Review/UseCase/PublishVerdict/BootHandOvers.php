<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\PublishBootHandOver;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\HandedBackBoot;
use Intakt\Core\Watcher\Contract\HandedBackBoots;

// One decision for the pass and the delivery, so the pass never queues what the delivery would drop.
final readonly class BootHandOvers
{
    public function __construct(
        private HandedBackBoots $boots,
        private ReviewRounds $rounds,
    ) {
    }

    public function standingFor(PublishBootHandOver $command): ?HandedBackBoot
    {
        $handedBack = $this->boots->of($command->project, $command->change, $command->head);

        return $handedBack instanceof HandedBackBoot && !$this->hasALaterVerdict($command, $handedBack) ? $handedBack : null;
    }

    // A withdrawn round does not count, because the failed boot itself withdraws the round of a reviewed head, and that publication, which names no reason, comes after the hand-back.
    private function hasALaterVerdict(PublishBootHandOver $command, HandedBackBoot $handedBack): bool
    {
        return array_any($this->rounds->ofEverySpelling($command->project, $command->change), static fn (ReviewRound $round): bool => $round->headHash() === $command->head && !$round->hasStaleVerdicts() && ($round->publishedAt() ?? $handedBack->at) > $handedBack->at);
    }
}
