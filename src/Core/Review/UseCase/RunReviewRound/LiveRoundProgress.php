<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Contract\RoundProgress;
use Intakt\Core\Review\Contract\RoundUpdates;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\StopRequests;
use Intakt\Core\Review\UseCase\DecideRound\FailedVerdictSteps;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Uid\Uuid;

// One worker at a time reads a round's progress and publishes it, because two that read and published unordered could show "1 of 2" after "2 of 2", or an unfinished round after "Judged".
final readonly class LiveRoundProgress
{
    public function __construct(
        private ReviewRounds $rounds,
        private RoundUpdates $updates,
        private LockFactory $locks,
        private StopRequests $stops,
        private FailedVerdictSteps $failedJudgings,
    ) {
    }

    public function publishLatest(Uuid $roundId): void
    {
        $lock = $this->locks->createLock('review-round-progress-'.$roundId->toRfc4122());
        $published = null;

        // Tried without waiting, because the worker holding the lock reads the progress again after it lets go, and so publishes what this one found.
        while ($lock->acquire(false)) {
            try {
                $published = $this->publishedOnce($roundId, $published);
            } finally {
                $lock->release();
            }

            if ($this->progressOf($roundId)->isSameAs($published)) {
                return;
            }
        }
    }

    // Only after the lease that started the reviewer is committed, because a listener reads the ledger to show who is working.
    public function publishStartOf(RoundReviewer $reviewer): void
    {
        $roundId = $reviewer->round()->id();

        $this->updates->reviewerStarted($roundId, $reviewer->id()->toRfc4122());
        $this->publishLatest($roundId);
    }

    // Only after the verdict that answered the stop is stored, never inside its transaction, because a refused ledger row would roll back a stop that was already shown.
    public function publishStopOf(RoundReviewer $reviewer): void
    {
        $this->updates->reviewerStopped($reviewer->round()->id(), $reviewer->id()->toRfc4122());
    }

    private function publishedOnce(Uuid $roundId, ?RoundProgress $published): RoundProgress
    {
        $progress = $this->progressOf($roundId);

        if (!$progress->isSameAs($published)) {
            $this->updates->roundChanged($roundId, $progress);
        }

        return $progress;
    }

    // With the recorded failure of its judging, because it ends the round without changing any count, and a worker comparing counts alone would take the round as already published.
    private function progressOf(Uuid $roundId): RoundProgress
    {
        $round = $roundId->toRfc4122();

        $progress = $this->rounds->stored($round)->progress($this->stops->stoppedIn($roundId));

        return $this->failedJudgings->isRecorded($round) ? $progress->withFailedJudging() : $progress;
    }
}
