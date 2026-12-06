<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Plugin\Forge\Contract\ChangeId;

// How one step of a run ended, as its build_step_ended row records it; a stop cause only for a build job whose session was stopped, so the limits can be tuned from the recorded causes, and the session's usage only for a build job whose log was read, so the per-task total can count it from the ledger.
final readonly class EndedStep
{
    public function __construct(
        public BuildStep $step,
        public BuildStepOutcome $outcome,
        public ?string $failure,
        public ?BuildStopCause $stopCause,
        public ?SessionUsage $usage = null,
        public ?int $checkSeconds = null,
        public ?ChangeId $change = null,
        public ?string $branch = null,
        public ?string $head = null,
        public ?OutcomeCause $cause = null,
    ) {
    }

    // The branch and the pushed head only for a passed push, because a later run of the task on another branch finds the pull request opened on exactly this push through them, and not one another task opened on the same branch later.
    public static function ofPush(string $branch, string $head): self
    {
        return new self(
            BuildStep::Push,
            BuildStepOutcome::Passed,
            null,
            null,
            branch: $branch,
            head: $head,
        );
    }

    // The pull request it opened only for a passed pull request step, because a later run of the task finds the issue's pull request by it.
    public static function ofPullRequest(ChangeId $change): self
    {
        return new self(BuildStep::PullRequest, BuildStepOutcome::Passed, null, null, change: $change);
    }

    // The check job's seconds only for a pre-push check whose job ran, so the per-task count of full check runs reads them from the ledger; the cause the check named for a failure that judged the head.
    public static function ofPrePushCheck(PrePushResult $checked): self
    {
        return new self(
            BuildStep::PrePushCheck,
            null === $checked->failure ? BuildStepOutcome::Passed : BuildStepOutcome::Failed,
            $checked->failure,
            null,
            checkSeconds: $checked->checkSeconds,
            cause: $checked->cause,
        );
    }

    public static function of(BuildStep $step, ?string $failure, ?BuildStopCause $stopCause = null): self
    {
        return new self($step, null === $failure ? BuildStepOutcome::Passed : BuildStepOutcome::Failed, $failure, $stopCause, cause: self::causeOfStop($failure, $stopCause));
    }

    public static function failedFor(BuildStep $step, string $failure, OutcomeCause $cause): self
    {
        return new self($step, BuildStepOutcome::Failed, $failure, null, cause: $cause);
    }

    public static function ofBuildJob(?string $failure, BuildJobOutcome $job): self
    {
        return new self(BuildStep::BuildJob, null === $failure ? BuildStepOutcome::Passed : BuildStepOutcome::Failed, $failure, $job->stopCause, $job->usage, cause: self::causeOfStop($failure, $job->stopCause));
    }

    // The job's stop cause and usage stay, but no cause, because what failed after the job ended (clearing or storing a parked question) is not what the stop did.
    public static function failedAfterBuildJob(string $failure, BuildJobOutcome $job): self
    {
        return new self(BuildStep::BuildJob, BuildStepOutcome::Failed, $failure, $job->stopCause, $job->usage);
    }

    // The job's stop cause and usage too, because a job can ask its question after it was stopped, and its usage still counts toward the per-task total.
    public static function asked(?BuildJobOutcome $job): self
    {
        return new self(BuildStep::BuildJob, BuildStepOutcome::Asked, null, $job?->stopCause, $job?->usage, cause: OutcomeCause::Question);
    }

    // Only for a failed step, because a job that built after a stop goes on and its outcome may still be a merge.
    private static function causeOfStop(?string $failure, ?BuildStopCause $stopCause): ?OutcomeCause
    {
        return null === $failure ? null : $stopCause?->outcomeCause();
    }
}
