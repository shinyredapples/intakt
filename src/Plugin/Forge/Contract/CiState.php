<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Folding the runs into one outcome happens here, because the watcher and the lanes must judge the same head alike and no forge should repeat it.
final readonly class CiState
{
    // A failed or cancelled run is final, so it decides the head while other runs still go; see docs/design/05-architecture/08-merge.md.
    private const array PRECEDENCE = [CiRunState::Failed, CiRunState::Cancelled, CiRunState::Queued, CiRunState::Unfinished, CiRunState::Succeeded];

    /**
     * @param list<CiRun> $runs
     */
    public function __construct(
        public CommitId $head,
        public array $runs,
    ) {
    }

    // Null when no run is left, because a head whose CI never started takes the missed-start path instead of waiting like a running one.
    public function decidingState(): ?CiRunState
    {
        $runs = $this->withoutReplacedRuns()->runs;

        return array_find(self::PRECEDENCE, static fn (CiRunState $state): bool => array_any($runs, static fn (CiRun $run): bool => $run->state === $state));
    }

    // Every run left after the replaced ones has finished, and one is left, because a superseded queued run is not CI still to come.
    public function hasSettled(): bool
    {
        $runs = $this->withoutReplacedRuns()->runs;

        return [] !== $runs && !array_any($runs, static fn (CiRun $run): bool => in_array($run->state, [CiRunState::Queued, CiRunState::Unfinished], true));
    }

    // Dropped because a newer run of the same origin on the same head replaced it, see docs/design/05-architecture/08-merge.md.
    private function withoutReplacedRuns(): self
    {
        $runs = $this->runs;
        $kept = array_filter($runs, static fn (CiRun $run): bool => !in_array($run->state, [CiRunState::Queued, CiRunState::Cancelled], true)
            || !array_any($runs, static fn (CiRun $other): bool => $other->isNewerRunOf($run)));

        return new self($this->head, array_values($kept));
    }
}
