<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Folding the runs into one outcome is the caller's rule, because then no forge repeats it.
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

    // A cancelled or queued run that a newer run of the same origin on the same head replaced says nothing about the head, see docs/design/05-architecture/08-merge.md.
    public function withoutReplacedRuns(): self
    {
        $runs = $this->runs;
        $kept = array_filter($runs, static fn (CiRun $run): bool => !in_array($run->state, [CiRunState::Cancelled, CiRunState::Queued], true)
            || !array_any($runs, static fn (CiRun $other): bool => $other->isNewerRunOf($run)));

        return new self($this->head, array_values($kept));
    }
}
