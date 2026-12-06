<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Folding the runs into one outcome is the caller's rule, because then no forge repeats it; the two rules every caller shares live here, so the watcher and the review lane read a head alike.
final readonly class CiState
{
    /**
     * @param list<CiRun> $runs
     */
    public function __construct(
        public CommitId $head,
        public array $runs,
    ) {
    }

    public function has(CiRunState $state): bool
    {
        return array_any($this->runs, static fn (CiRun $run): bool => $run->state === $state);
    }

    public function isEmpty(): bool
    {
        return [] === $this->runs;
    }

    // Dropped because a newer run of the same origin on the same head replaced it, see docs/design/05-architecture/08-merge.md.
    public function withoutReplacedRuns(): self
    {
        $kept = array_filter($this->runs, fn (CiRun $run): bool => !in_array($run->state, [CiRunState::Cancelled, CiRunState::Queued], true)
            || !array_any($this->runs, static fn (CiRun $other): bool => $other->isNewerRunOf($run)));

        return new self($this->head, array_values($kept));
    }

    // A failure ends it while other runs still go, because a failure is final; a cancelled run is waited on, never read as an outcome.
    public function hasFinished(): bool
    {
        $current = $this->withoutReplacedRuns();

        return $current->has(CiRunState::Failed)
            || (!$current->isEmpty() && !$current->has(CiRunState::Queued) && !$current->has(CiRunState::Unfinished) && !$current->has(CiRunState::Cancelled));
    }
}
