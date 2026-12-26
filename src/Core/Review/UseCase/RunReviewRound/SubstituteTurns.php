<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Closure;
use Doctrine\DBAL\Exception\RetryableException;
use Intakt\Core\Review\Domain\RoundReviewer;
use Symfony\Component\Uid\Uuid;

// Decides when a reviewer whose own model cannot be served goes to a substitute, because beside a certain rejection the head goes back to the builder whatever a substitute says and its review would only cost.
final readonly class SubstituteTurns
{
    public const string SKIPPED = 'its own model could not be served, and no substitute was asked because another reviewer already asked for changes';

    public function __construct(
        private ReviewerPanels $panels,
        private ReviewerLeases $leases,
        private CertainRejection $rejection,
    ) {
    }

    // Asked before the reviewer is started, because every start writes a ledger row and builds a brief, and a wait can last as long as another review.
    /**
     * @throws AwaitingReviewerAnswers
     */
    public function waitForTheOthers(string $reviewerId): void
    {
        $id = Uuid::fromString($reviewerId);
        $panel = $this->panels->reviewersInRoundOf($id);
        $reviewer = array_find($panel, static fn (RoundReviewer $one): bool => $one->id()->equals($id));

        if ($reviewer instanceof RoundReviewer && $reviewer->waitsForASubstitute() && SubstituteTurn::Later === $this->turnOf($reviewer, $panel)) {
            throw AwaitingReviewerAnswers::lookAgainLater();
        }
    }

    // The same attempt in the same conversation, because the vendor refused before it asked any model; a lock goes back like a locked brief, because no model was asked yet.
    /**
     * @param Closure(RoundReviewer): void $review
     *
     * @throws AwaitingReviewerAnswers
     * @throws BriefLocked
     */
    public function reviewOnItsTurn(RoundReviewer $attempt, Closure $review): void
    {
        $allowed = $this->allowedAttemptOf($attempt);

        if ($allowed instanceof RoundReviewer) {
            $review($allowed);
        }
    }

    // Null when nothing is left to review, because the attempt ended without a substitute or another worker took it over.
    /**
     * @throws AwaitingReviewerAnswers
     * @throws BriefLocked
     */
    private function allowedAttemptOf(RoundReviewer $attempt): ?RoundReviewer
    {
        try {
            // Recorded before the others are read, because of two reviewers that need a substitute at once the later one then sees the earlier one, so they never both wait for each other.
            $stored = $this->leases->recordSubstituteNeeded($attempt);

            return $stored instanceof RoundReviewer ? $this->sentOnItsTurn($stored) : null;
        } catch (RetryableException $lock) {
            throw BriefLocked::afterHandingBack($attempt, $this->leases->handBack(...), $lock);
        }
    }

    // Decided on what the others have committed, without their row locks, because a finished reviewer stays finished and an answer still being stored only makes this one wait once more.
    /**
     * @param list<RoundReviewer> $panel
     */
    private function turnOf(RoundReviewer $reviewer, array $panel): SubstituteTurn
    {
        if ($this->rejection->standsIn($reviewer->round(), $panel)) {
            return SubstituteTurn::Skipped;
        }

        $othersAreSettled = array_all($panel, static fn (RoundReviewer $one): bool => $one->id()->equals($reviewer->id()) || $one->isFinished() || $one->needsSubstitute());

        return $othersAreSettled ? SubstituteTurn::Now : SubstituteTurn::Later;
    }

    /**
     * @throws AwaitingReviewerAnswers
     */
    private function sentOnItsTurn(RoundReviewer $attempt): ?RoundReviewer
    {
        return match ($this->turnOf($attempt, $this->panels->reviewersInRoundOf($attempt->id()))) {
            SubstituteTurn::Now => $attempt,
            SubstituteTurn::Later => $this->handBackToWait($attempt),
            SubstituteTurn::Skipped => $this->endWithoutASubstitute($attempt),
        };
    }

    /**
     * @throws AwaitingReviewerAnswers
     */
    private function handBackToWait(RoundReviewer $attempt): never
    {
        $this->leases->handBack($attempt);

        throw AwaitingReviewerAnswers::lookAgainLater();
    }

    private function endWithoutASubstitute(RoundReviewer $attempt): null
    {
        $this->leases->recordOutage($attempt, self::SKIPPED);

        return null;
    }
}
