<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ReadVerdicts;

use Intakt\Core\Platform\Contract\AsQueryHandler;
use Intakt\Core\Review\Contract\EarlierReviewTokens;
use Intakt\Core\Review\Contract\EarlierRoundsOnHead;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\ReviewToken;

#[AsQueryHandler]
final readonly class EarlierRoundsOnHeadHandler
{
    public function __construct(
        private ReviewRounds $rounds,
    ) {
    }

    public function __invoke(EarlierRoundsOnHead $query): EarlierReviewTokens
    {
        $earlier = $this->earlierOnItsHead($this->rounds->stored($query->roundId));

        // The round's id, because a round publishes under it (VerdictForTheLoop).
        return new EarlierReviewTokens(array_map(static fn (ReviewRound $round): ReviewToken => new ReviewToken($round->id()->toRfc4122()), $earlier));
    }

    // Whatever became of them since, because a section stays Intakt's own write after its round went stale or another one was judged.
    /**
     * @return list<ReviewRound>
     */
    private function earlierOnItsHead(ReviewRound $round): array
    {
        $ofHead = array_values(array_filter($this->rounds->ofEverySpelling($round->project(), $round->change()), static fn (ReviewRound $other): bool => $other->sharesHeadWith($round)));
        $position = array_find_key($ofHead, static fn (ReviewRound $other): bool => $other->id()->equals($round->id()));

        return null === $position ? [] : array_slice($ofHead, $position + 1);
    }
}
