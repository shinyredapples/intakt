<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Domain\RoundReviewer;
use Symfony\Component\Uid\Uuid;
use Throwable;

// Stores a reviewer's answer, from the call that gave it or from the message RetryVerdictStore sent back with it, so both paths show a stop and complete the round the same way.
final readonly class ReviewerVerdicts
{
    public function __construct(
        private ReviewerLeases $leases,
        private ReviewRounds $rounds,
        private LiveRoundProgress $progress,
        private EntityManagerInterface $entities,
    ) {
    }

    // The stop is shown only after the verdict committed, because the stored verdict is what answered it.
    /**
     * @throws VerdictStoreLocked
     */
    public function store(RoundReviewer $reviewer, PendingVerdict $pending): void
    {
        if ($this->leases->recordVerdict($reviewer, $pending)) {
            $this->progress->publishStopOf($reviewer);
        }
    }

    // Only while the attempt that answered still runs, because anything decided since (a stop, the ceiling, another worker's new attempt) stands. A lock on the lookup or the completion counts as another store too, so the message goes back on the stores' own bound and not on Messenger's count, which held or rate-limited deliveries may have used up.
    /**
     * @throws VerdictStoreLocked
     */
    public function storeAgain(string $reviewerId, PendingVerdict $pending): void
    {
        $again = $pending->afterAnotherStore();
        $reviewer = VerdictStoreLocked::raisedBy($again, fn (): RoundReviewer => $this->current($reviewerId));
        $roundId = $reviewer->round()->id();

        try {
            if ($again->isFor($reviewer)) {
                $this->store($reviewer, $again);
            }

            VerdictStoreLocked::raisedBy($again, fn () => $this->rounds->completeWhenEveryReviewerIsIn($roundId));
            // Boundary: republishes the stored round and rethrows, because a store that failed again left the reviewer running and its message goes back to the queue.
        } catch (Throwable $notStored) {
            $this->progress->publishLatest($roundId);

            throw $notStored;
        }

        $this->progress->publishLatest($roundId);
    }

    // Read without a lock, because it only finds the attempt the answer belongs to; whether the answer may still be stored is decided again on the locked row.
    private function current(string $reviewerId): RoundReviewer
    {
        $this->entities->clear();
        $reviewer = $this->entities->find(RoundReviewer::class, Uuid::fromString($reviewerId)) ?? throw ReviewerNotFound::for($reviewerId);
        $this->entities->initializeObject($reviewer->round());

        return $reviewer;
    }
}
