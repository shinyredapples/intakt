<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Review\Contract\CatchUpRunNotRequested;
use Intakt\Core\Review\Contract\CatchUpRunRequested;
use Intakt\Core\Review\Contract\FailedCatchUp;
use Intakt\Core\Review\Contract\FailedCatchUps;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewEventNotRecorded;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use NoDiscard;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Lock\LockFactory;

// The ledger says which hand-overs stand, as for ReviewCycleHandOvers, because the failed retry's own row is the hand-over and a worker that died right after it lost nothing.
#[AsAlias(FailedCatchUps::class)]
final readonly class CatchUpHandOvers implements FailedCatchUps
{
    private const string LOCK = 'intakt-catch-up-hand-overs';

    public function __construct(
        private DueCatchUps $due,
        private RoundLedger $ledger,
        private LockFactory $locks,
    ) {
    }

    #[Override]
    public function handedOver(): array
    {
        return array_values(array_filter(array_map(static fn (CatchUpHistory $catchUp): ?FailedCatchUp => $catchUp->handOver(), $this->due->histories())));
    }

    // Under a lock of its own, because two requests that both read the hand-over would both claim it. Never the review lock, because a run of another catch-up can hold that for an hour, and no run starts for one that is handed over.
    #[Override]
    #[NoDiscard]
    public function requestRunAfter(string $failedRun): bool
    {
        $lock = $this->locks->createLock(self::LOCK);
        $lock->acquire(blocking: true);

        try {
            return $this->claimed($failedRun);
        } catch (ReviewEventNotRecorded $refused) {
            throw CatchUpRunNotRequested::because($refused);
        } finally {
            $lock->release();
        }
    }

    private function claimed(string $failedRun): bool
    {
        $handedOver = array_find($this->due->histories(), static fn (CatchUpHistory $catchUp): bool => $failedRun === $catchUp->handOver()?->failedRun);

        if (!$handedOver instanceof CatchUpHistory) {
            return false;
        }

        $this->ledger->catchUpRunRequested(new CatchUpRunRequested($handedOver->due->round, $handedOver->due->reviewer, $failedRun));

        return true;
    }
}
