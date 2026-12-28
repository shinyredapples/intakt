<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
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

    /**
     * @param list<CatchUpEnded|null> $runs
     * @param list<string>            $answeredRuns
     */
    public function __construct(
        public CatchUpDue $due,
        private array $runs,
        // Named by the failed run each request answers, because a request must not count for a later failure.
        private array $answeredRuns,
    ) {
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

    // Null unless it waits for the Maintainer: the retry failed too and no run was asked for since.
    public function handOver(): ?FailedCatchUp
    {
        $failed = $this->lastRun();
        $waits = $this->hasOnlyFailed() && count($this->runs) >= self::AUTOMATIC_RUNS && !$this->isGivenUp() && !$this->isAnswered();

        return $waits && $failed instanceof CatchUpEnded ? new FailedCatchUp($this->due->project, $this->due->change, $this->due->role, $failed->run, $failed->reason) : null;
    }

    public function isGivenUp(): bool
    {
        return $this->hasOnlyFailed() && count($this->runs) >= self::MOST_RUNS;
    }

    // A run whose row cannot be read closes the catch-up, because it may hold a verdict and a review nobody asked for costs an account.
    private function hasOnlyFailed(): bool
    {
        return array_all($this->runs, static fn (?CatchUpEnded $run): bool => $run instanceof CatchUpEnded && $run->failed());
    }

    private function lastRun(): ?CatchUpEnded
    {
        return array_last($this->runs);
    }

    private function isAnswered(): bool
    {
        return in_array($this->lastRun()?->run, $this->answeredRuns, true);
    }
}
