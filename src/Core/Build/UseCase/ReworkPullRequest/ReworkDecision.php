<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\FailedCheck;
use Intakt\Core\Build\Contract\MergeMainCause;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Lock\LockInterface;

final readonly class ReworkDecision
{
    /**
     * @param list<FailedCheck> $failedChecks
     */
    private function __construct(
        public ?ReworkRefusal $refusal,
        public int $run,
        public ?OpenChange $change = null,
        public array $failedChecks = [],
        public ?string $release = null,
        // The blocker's merge commit, which the pushed head must contain, and the lock that says the run is alive.
        public ?CommitId $blockerMerge = null,
        public ?LockInterface $running = null,
        private ?MergeMainCause $mergeMain = null,
        public ?string $ownerNote = null,
        // Held until the run ended, so no second run of a head it was sent back at or pushed starts beside it.
        public ?ReworkHeadLocks $headLocks = null,
    ) {
    }

    // With the pull request and the failed checks it was decided on, because the input is assembled for exactly that head and that CI answer.
    /**
     * @param list<FailedCheck> $failedChecks
     */
    public static function accepted(int $run, OpenChange $change, array $failedChecks): self
    {
        return new self(null, $run, $change, $failedChecks);
    }

    // The id of the hold release this run spends, so no later run of the unchanged head merges main for that hold again.
    public function spending(?string $release): self
    {
        return clone($this, ['release' => $release]);
    }

    public function ofARedHeadBehindMain(): self
    {
        return clone($this, ['mergeMain' => MergeMainCause::RedCiBehindMain]);
    }

    // Counts no rework run, because the head was never sent back (docs/design/05-architecture/08-merge.md#blockers).
    public static function mergeAfterBlocker(OpenChange $change, string $handOver, CommitId $mergeCommit): self
    {
        return new self(null, 0, $change, [], $handOver, $mergeCommit);
    }

    public function runningUnder(LockInterface $lock): self
    {
        return clone($this, ['running' => $lock]);
    }

    public function holdingItsHeads(ReworkHeadLocks $locks): self
    {
        return clone($this, ['headLocks' => $locks]);
    }

    // The note the decision read, because an approval recorded since then would leave a rework accepted for a send-back with nothing to fix.
    public function answering(?string $ownerNote): self
    {
        return clone($this, ['ownerNote' => $ownerNote]);
    }

    // Red CI first, because a released head that is red behind main must still learn that CI checks the merge.
    public function mergeMainCause(): ?MergeMainCause
    {
        return $this->mergeMain ?? (null === $this->release ? null : MergeMainCause::HeadHeld);
    }

    public static function refused(ReworkRefusal $refusal): self
    {
        return new self($refusal, 0);
    }

    // With the pull request, because the task it answers is handed over at the run limit.
    public static function limitReached(OpenChange $change): self
    {
        return new self(ReworkRefusal::RunLimitReached, 0, $change);
    }

    // With the pull request, because the task it answers is handed over at the review budget too.
    public static function reviewBudgetReached(OpenChange $change): self
    {
        return new self(ReworkRefusal::ReviewBudgetReached, 0, $change);
    }

    // With the pull request, because the task it answers is handed over for a split, also when the lane holds no entry of the head.
    public static function pastSplitTier(OpenChange $change): self
    {
        return new self(ReworkRefusal::PastSplitTier, 0, $change);
    }

    // The cause of a refusal that hands the task over, so the command never builds a task that must wait for a person and the Maintainer sees why it came.
    public function handOverCause(): ?OutcomeCause
    {
        return match ($this->refusal) {
            null => $this->blockerMerge instanceof CommitId ? OutcomeCause::BlockerMerge : null,
            ReworkRefusal::RunLimitReached => OutcomeCause::ReviewCycles,
            ReworkRefusal::ReviewBudgetReached => OutcomeCause::ReviewBudget,
            ReworkRefusal::PastSplitTier => OutcomeCause::SplitTier,
            default => null,
        };
    }
}
