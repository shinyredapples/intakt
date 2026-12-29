<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Intakt\Core\Review\Contract\CatchUpState;
use Intakt\Core\Review\Contract\CatchUpStatus;
use Intakt\Core\Review\Contract\CatchUpTaskSettled;
use Intakt\Core\Review\Contract\CatchUpTaskUnfiled;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\FailedCatchUp;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Whose turn a catch-up is, read from its rows alone, because a state kept beside them could be lost or doubled by a crash between the two writes.
#[Exclude]
final readonly class CatchUpHistory
{
    // The first run and one retry, because a review that failed on two accounts is no fault of an account and needs a person.
    private const int AUTOMATIC_RUNS = 2;

    // With each run the Maintainer starts, because a review that failed this often is given up instead of using up an account.
    private const int MOST_RUNS = 3;

    // Blames nobody, because a blocked row without its reason does not say what stopped the review.
    private const string NO_REASON = 'No reason was recorded.';

    /**
     * @param list<RecordedRun>        $runs
     * @param list<string>             $answeredRuns
     * @param list<CatchUpTaskSettled> $settledTasks
     * @param list<CatchUpTaskUnfiled> $unfiledTasks
     */
    public function __construct(
        public CatchUpDue $due,
        private array $runs,
        // Named by the failed run each request answers, because a request must not count for a later failure.
        private array $answeredRuns,
        // Without a row this release cannot read or that names no single outcome, because filing that task again finds the one filed before.
        private array $settledTasks,
        private array $unfiledTasks,
    ) {
    }

    // Told from the rows alone, because a worker may have died between the rejection's row and its task's.
    public function owedTask(): ?OwedTask
    {
        foreach ($this->runs as $run) {
            $ended = $run->ended;

            if ($ended instanceof CatchUpEnded && $this->hasRejected($ended) && !$this->settledTaskOf($ended) instanceof CatchUpTaskSettled) {
                return new OwedTask($this->due, $ended, $run->recordedAt, $this->lastFailureToFile($ended));
            }
        }

        return null;
    }

    // The newest of each run, also of a rejection settled since, because a worker may have died before the notice and the next try filed the task.
    /**
     * @return array<CatchUpTaskUnfiled>
     */
    public function recordedFailuresToFile(): array
    {
        return array_column($this->unfiledTasks, null, 'run');
    }

    // Null while there is nothing Intakt may start. A run the Maintainer asked for may use any account, because a person looked at the failure and only the retry must prove that no account was at fault.
    public function nextAttempt(): ?CatchUpAttempt
    {
        return match (true) {
            !$this->hasOnlyFailed() => null,
            count($this->runs) < self::AUTOMATIC_RUNS => new CatchUpAttempt($this->due, $this->lastRun()?->account),
            count($this->runs) < self::MOST_RUNS && $this->isAnswered() => new CatchUpAttempt($this->due),
            default => null,
        };
    }

    public function handOver(): ?FailedCatchUp
    {
        $failed = $this->lastRun();
        $waits = $this->hasOnlyFailed() && count($this->runs) >= self::AUTOMATIC_RUNS && !$this->isGivenUp() && !$this->isAnswered();

        return $waits && $failed instanceof CatchUpEnded ? new FailedCatchUp($this->due->project, $this->due->change, $this->due->role, $failed->run, $failed->reason ?? $this->settledTaskOf($failed)?->refusal) : null;
    }

    public function isGivenUp(): bool
    {
        return $this->hasOnlyFailed() && count($this->runs) >= self::MOST_RUNS;
    }

    // From the same rules as the runs, so the dashboard never says anything else than what Intakt does next.
    public function state(): CatchUpState
    {
        $owed = $this->owedTask();

        if ($owed instanceof OwedTask) {
            return new CatchUpState($this->due, CatchUpStatus::TaskOwed, count($this->runs), $owed->lastFailure?->reason);
        }

        return $this->hasOnlyFailed() ? $this->openState() : $this->closedState();
    }

    // As a round publishes it, because an approval that still lists a P1 on merged code would otherwise stay in a row nobody is pointed to.
    private function hasRejected(CatchUpEnded $run): bool
    {
        return $run->decision instanceof Decision && Decision::Changes === new ChangeDecision()->published($run->decision, $run->findings);
    }

    private function settledTaskOf(CatchUpEnded $run): ?CatchUpTaskSettled
    {
        return array_find($this->settledTasks, static fn (CatchUpTaskSettled $settled): bool => $settled->run === $run->run);
    }

    private function lastFailureToFile(CatchUpEnded $run): ?CatchUpTaskUnfiled
    {
        return array_last(array_filter($this->unfiledTasks, static fn (CatchUpTaskUnfiled $unfiled): bool => $unfiled->run === $run->run));
    }

    // A run whose row cannot be read closes the catch-up, because it may hold a verdict and a review nobody asked for costs an account.
    private function hasOnlyFailed(): bool
    {
        return array_all($this->runs, fn (RecordedRun $run): bool => !$this->closes($run));
    }

    private function closes(RecordedRun $run): bool
    {
        return !$run->ended instanceof CatchUpEnded || !$this->hasFailed($run->ended);
    }

    // Also a rejection whose text may not be filed, because nobody would ever read that review.
    private function hasFailed(CatchUpEnded $run): bool
    {
        return $run->failed() || null !== $this->settledTaskOf($run)?->refusal;
    }

    private function lastRun(): ?CatchUpEnded
    {
        return array_last($this->runs)?->ended;
    }

    private function isAnswered(): bool
    {
        return in_array($this->lastRun()?->run, $this->answeredRuns, true);
    }

    private function openState(): CatchUpState
    {
        $status = match (true) {
            [] === $this->runs => CatchUpStatus::Waiting,
            $this->isGivenUp() => CatchUpStatus::GivenUp,
            $this->handOver() instanceof FailedCatchUp => CatchUpStatus::HandedOver,
            count($this->runs) < self::AUTOMATIC_RUNS => CatchUpStatus::WaitingForRetry,
            default => CatchUpStatus::RunRequested,
        };

        return new CatchUpState($this->due, $status, count($this->runs), $this->lastProblem());
    }

    // The recorded reason also of a blocked run, because a run is recorded as blocked only for a verdict Intakt gave, so its reason is Intakt's own sentence.
    private function lastProblem(): ?string
    {
        $failed = $this->lastRun();

        return $failed instanceof CatchUpEnded ? $failed->reason ?? $this->settledTaskOf($failed)->refusal ?? self::NO_REASON : null;
    }

    private function closedState(): CatchUpState
    {
        $closing = array_find($this->runs, $this->closes(...))?->ended;
        $tries = count($this->runs);

        return match (true) {
            !$closing instanceof CatchUpEnded => new CatchUpState($this->due, CatchUpStatus::Unreadable, $tries),
            $this->hasRejected($closing) => new CatchUpState($this->due, CatchUpStatus::TaskFiled, $tries, task: $this->settledTaskOf($closing)?->task),
            default => new CatchUpState($this->due, CatchUpStatus::Approved, $tries, followUps: $closing->followUps),
        };
    }
}
