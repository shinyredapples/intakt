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
            $this->runTheFirstThatMayRun();
        } finally {
            $lock->release();
        }
    }

    // Past one whose vendor refused after all, because another reviewer's vendor may have room and the refused one stays due.
    private function runTheFirstThatMayRun(): void
    {
        foreach ($this->due->inOrder() as $due) {
            $ended = $this->mayRun($due) ? $this->reviews->run($due) : null;

            if ($ended instanceof CatchUpEnded) {
                $this->rounds->inOneTransaction(fn () => $this->ledger->catchUpEnded($ended));

                return;
            }
        }
    }

    // Asked for each one, because a refused call takes time in which a pause can begin or a live head can arrive.
    private function mayRun(CatchUpDue $due): bool
    {
        if (!$this->guard->decideRound()->admits()) {
            return false;
        }

        $model = $this->room->freeModelOf($due->project, $due->tier);

        return $model instanceof ResolvedModel && !$this->live->waitsFor($model) && $this->hasItsProxyImage($due->project);
    }

    // Asked before the review, because without the image its job fails, and a catch-up that ended is never run again.
    private function hasItsProxyImage(string $project): bool
    {
        try {
            $this->proxy->requireReadyFor($project);
        } catch (ReviewProxyUnavailable) {
            return false;
        }

        return true;
    }
}
