<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\FailedCheck;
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
        // Only for the merge of main a held head takes once its blocker merged: the blocker's merge commit, which the pushed head must contain.
        public ?CommitId $blockerMerge = null,
        public ?LockInterface $running = null,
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

    // The id of the hold release this run spends, so only this run merges main and no later run of the unchanged head reuses it.
    public function spending(?string $release): self
    {
        return new self($this->refusal, $this->run, $this->change, $this->failedChecks, $release);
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

    public function mergesMain(): bool
    {
        return null !== $this->release;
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

    // The cause of a refusal that hands the task over, or of a failed merge of main after a blocker, so the command never builds a task that must wait for a person and the Maintainer sees why it came.
    public function handOverCause(): ?OutcomeCause
    {
        return match ($this->refusal) {
            null => $this->blockerMerge instanceof CommitId ? OutcomeCause::BlockerMerge : null,
            ReworkRefusal::RunLimitReached => OutcomeCause::ReviewCycles,
            ReworkRefusal::ReviewBudgetReached => OutcomeCause::ReviewBudget,
            default => null,
        };
    }
}
