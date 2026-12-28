<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ReadVerdicts;

use Intakt\Core\Platform\Contract\AsQueryHandler;
use Intakt\Core\Review\Contract\ReviewTokensOnHead;
use Intakt\Core\Review\Contract\RoundsOnHead;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\ReviewToken;

#[AsQueryHandler]
final readonly class RoundsOnHeadHandler
{
    public function __construct(
        private ReviewRounds $rounds,
    ) {
    }

    // Whatever became of the rounds since, because a section stays Intakt's own write after its round went stale or another one was judged.
    public function __invoke(RoundsOnHead $query): ReviewTokensOnHead
    {
        $onHead = array_filter($this->rounds->ofEverySpelling($query->project, $query->change), static fn (ReviewRound $round): bool => $round->headHash() === $query->head->hash);

        // The round's id, because a round publishes under it (VerdictForTheLoop).
        return new ReviewTokensOnHead(array_values(array_map(static fn (ReviewRound $round): ReviewToken => new ReviewToken($round->id()->toRfc4122()), $onHead)));
    }
}
