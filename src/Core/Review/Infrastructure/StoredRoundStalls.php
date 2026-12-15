<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\RoundStalls;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\ReviewChange\UpperWait;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

// The round's start is read from its version 7 id, as the conversation retention reads it, because the round row stores no start time of its own.
final readonly class StoredRoundStalls implements RoundStalls
{
    public function __construct(
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
        private UpperWait $upperWait,
    ) {
    }

    public function pastItsWaitCeiling(string $roundId): bool
    {
        if (!Uuid::isValid($roundId)) {
            return false;
        }

        $round = Uuid::fromString($roundId);
        $reviewers = $this->reviewersOf($round);

        if (!$round instanceof UuidV7 || 0 === $reviewers) {
            return false;
        }

        $seconds = $this->upperWait->secondsForReviewers($reviewers);

        return $this->clock->now() >= $round->getDateTime()->modify('+'.$seconds.' seconds');
    }

    // Counted and not loaded, because a loaded round would keep its whole diff in the worker's entity manager.
    private function reviewersOf(Uuid $round): int
    {
        $reviewers = $this->entities->createQueryBuilder()
            ->select('COUNT(reviewer.id)')
            ->from(ReviewRound::class, 'round')
            ->join('round.reviewers', 'reviewer')
            ->where('round.id = :round')
            // Bound by the id's type, because a text parameter misses the binary UUID SQLite stores.
            ->setParameter('round', $round, UuidType::NAME)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $reviewers;
    }
}
