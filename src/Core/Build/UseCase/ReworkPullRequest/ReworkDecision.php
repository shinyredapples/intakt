<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\FailedCheck;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Plugin\Forge\Contract\OpenChange;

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
        public bool $mergeMain = false,
    ) {
    }

    // With the pull request, the failed checks and the release it was decided on, because the input is assembled for exactly that head and that CI answer, and only this run spends the release.
    /**
     * @param list<FailedCheck> $failedChecks
     */
    public static function accepted(int $run, OpenChange $change, array $failedChecks, bool $mergeMain = false): self
    {
        return new self(null, $run, $change, $failedChecks, $mergeMain);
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

    // The cause of a refusal that hands the task over, so the command never builds a task that must wait for a person and the Maintainer sees why it came.
    public function handOverCause(): ?OutcomeCause
    {
        return match ($this->refusal) {
            ReworkRefusal::RunLimitReached => OutcomeCause::ReviewCycles,
            ReworkRefusal::ReviewBudgetReached => OutcomeCause::ReviewBudget,
            default => null,
        };
    }
}
