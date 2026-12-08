<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Budget\Contract\BudgetServices;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Review\Domain\RoundReviewer;
use Symfony\Component\Lock\LockFactory;

// The start gate is asked before the lease is taken, so a refused delivery touches only an interrupted reviewer's row and a reviewer another worker runs keeps running; both under the lock a deploy takes to close admission, so a deploy that finds no reviewer running never meets one started after it looked.
final readonly class ReviewerAdmission
{
    public function __construct(
        private StartGuard $guard,
        private ReviewerLeases $leases,
        private LockFactory $locks,
    ) {
    }

    // Null when the start gate refuses, so the caller queues the delivery again.
    /**
     * @throws ReviewerNotFound
     * @throws ReviewerStillHeld
     */
    public function take(string $reviewerId): ?RoundReviewer
    {
        $lock = $this->locks->createLock(BudgetServices::ADMISSION_LOCK);
        $lock->acquire(true);

        try {
            return $this->guard->decideRound()->admits() ? $this->leases->take($reviewerId) : null;
        } finally {
            $lock->release();
        }
    }
}
