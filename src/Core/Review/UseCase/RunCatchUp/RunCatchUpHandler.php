<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Symfony\Component\Lock\LockFactory;

#[AsCommandHandler(handles: RunCatchUp::class)]
final readonly class RunCatchUpHandler
{
    private const string LOCK = 'intakt-catch-up-review';

    public function __construct(
        private LockFactory $locks,
        private StartGuard $guard,
        private DueCatchUps $due,
        private ReviewerRoom $room,
        private LiveReviewDemand $live,
        private ReviewProxy $proxy,
        private CatchUpReview $reviews,
        private ReviewRounds $rounds,
        private RoundLedger $ledger,
        private CatchUpTasks $tasks,
        private UnfiledCatchUpTasks $unfiled,
        private GivenUpCatchUps $givenUp,
    ) {
    }

    // One lock for the install, held from the read of the queue until the result is stored, because a second worker that read the queue in between would run the same catch-up again. Without an end, because a review can take an hour; tried without waiting, because the next message asks again anyway.
    public function __invoke(): void
    {
        $lock = $this->locks->createLock(self::LOCK, ttl: null);

        if (!$lock->acquire(blocking: false)) {
            return;
        }

        try {
            // Before the notices, because a task refused here can be the third failure and one filed here needs no owner.
            $this->tasks->fileOwed();
            $this->unfiled->tellTheOwner();
            // Before the review, because that can take an hour; a run that fails for the last time is told by the next message, a minute later, which is also what a worker that died in between leaves to it.
            $this->givenUp->tellTheOwner();
            $this->runTheFirstThatMayRun();
        } finally {
            $lock->release();
        }
    }

    // Past one whose vendor refused after all, because another reviewer's vendor may have room and the refused one stays due.
    private function runTheFirstThatMayRun(): void
    {
        foreach ($this->due->inOrder() as $attempt) {
            $ended = $this->mayRun($attempt) ? $this->reviews->run($attempt) : null;

            if ($ended instanceof CatchUpEnded) {
                $this->rounds->inOneTransaction(fn () => $this->ledger->catchUpEnded($ended));
                // Only once the result is committed, because a crash after the filing must find the rejection on record.
                $this->tasks->fileOwedBy($ended);

                return;
            }
        }
    }

    // Asked for each one, because a refused call takes time in which a pause can begin or a live head can arrive.
    private function mayRun(CatchUpAttempt $attempt): bool
    {
        if (!$this->guard->decideRound()->admits()) {
            return false;
        }

        $model = $this->room->freeModelFor($attempt);

        return $model instanceof ResolvedModel && !$this->live->waitsFor($model) && $this->hasItsProxyImage($attempt->due);
    }

    // Asked before the review, because without the image its job fails, and a failed run uses up one of the catch-up's few attempts.
    private function hasItsProxyImage(CatchUpDue $due): bool
    {
        try {
            $this->proxy->requireReadyFor($due->project, $due->tier);
        } catch (ReviewProxyUnavailable) {
            return false;
        }

        return true;
    }
}
