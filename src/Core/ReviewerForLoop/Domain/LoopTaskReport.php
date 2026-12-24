<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The same measures as TaskReport from what the loop leaves behind, because it writes no build row here.
#[Exclude]
final readonly class LoopTaskReport
{
    /**
     * @param list<LoopPullRequest> $pulls
     */
    public function __construct(
        private Week $week,
        private array $pulls,
        public bool $complete,
    ) {
    }

    /**
     * @return list<LoopTaskOutcomes>
     */
    public function tasks(): array
    {
        $pullsOfTasks = $this->pullsOfTasks();
        $tasks = array_map($this->outcomesOf(...), array_keys($pullsOfTasks), $pullsOfTasks);

        return array_values(array_filter($tasks, static fn (LoopTaskOutcomes $task): bool => null !== $task->builds->count || $task->cycles instanceof RecordedCount));
    }

    public function builds(): RecordedCount
    {
        return RecordedCount::sumOf(...array_column($this->tasks(), 'builds'));
    }

    public function sendBacks(): RecordedCount
    {
        return RecordedCount::sumOf(...array_column($this->tasks(), 'sendBacks'));
    }

    public function mergedTasks(): int
    {
        return count($this->cyclesOfMergedTasks());
    }

    public function cycles(): RecordedCount
    {
        return RecordedCount::sumOf(...$this->cyclesOfMergedTasks());
    }

    // Only those of the week, because an older one is no news and the number would only grow.
    public function pullRequestsWithoutTask(): int
    {
        return count(array_filter($this->pulls, fn (LoopPullRequest $pull): bool => [] === $pull->tasks() && ($this->week->holds($pull->openedAt()) || $this->isMergedInTheWeek($pull))));
    }

    /**
     * @return array<int, non-empty-list<LoopPullRequest>>
     */
    private function pullsOfTasks(): array
    {
        $pullsOfTasks = [];

        foreach ($this->pulls as $pull) {
            if (!$this->week->endsAfter($pull->openedAt())) {
                continue;
            }

            foreach ($pull->tasks() as $task) {
                $pullsOfTasks[$task][] = $pull;
            }
        }

        ksort($pullsOfTasks);

        return $pullsOfTasks;
    }

    // Builds are only ever a minimum, because a run of the loop that pushed nothing leaves no trace in the ledger or on the forge.
    /**
     * @param non-empty-list<LoopPullRequest> $pulls
     */
    private function outcomesOf(int $task, array $pulls): LoopTaskOutcomes
    {
        $opened = count(array_filter($pulls, fn (LoopPullRequest $pull): bool => $this->week->holds($pull->openedAt())));
        $sendBacks = $this->sendBacksOf(
            array_filter($pulls, fn (LoopPullRequest $pull): bool => $pull->couldGoBackIn($this->week)),
            $this->week->holds(...),
        );

        return new LoopTaskOutcomes($task, RecordedCount::atLeast($opened + ($sendBacks->count ?? 0)), $sendBacks, $this->cyclesOf($pulls));
    }

    /**
     * @param array<int, LoopPullRequest>       $pulls
     * @param callable(DateTimeImmutable): bool $counts
     */
    private function sendBacksOf(array $pulls, callable $counts): RecordedCount
    {
        return RecordedCount::sumOf(...array_values(array_map(static fn (LoopPullRequest $pull): RecordedCount => $pull->sendBacks($counts(...)), $pulls)));
    }

    // The definition of LedgerMergeCycles, because only equal definitions compare: the pull requests opened for the task and their send-backs up to its first merge.
    /**
     * @param non-empty-list<LoopPullRequest> $pulls
     */
    private function cyclesOf(array $pulls): ?RecordedCount
    {
        $merges = array_filter(array_map(static fn (LoopPullRequest $pull): ?DateTimeImmutable => $pull->mergedAt(), $pulls));
        $merge = [] === $merges ? null : min($merges);

        if (null === $merge || !$this->week->holds($merge)) {
            return null;
        }

        $opened = array_filter($pulls, static fn (LoopPullRequest $pull): bool => $pull->openedAt() <= $merge);
        $cycles = $this->sendBacksOf($opened, static fn (DateTimeImmutable $moment): bool => $moment <= $merge)->plus(count($opened));

        return $this->complete ? $cycles : $cycles->asMinimum();
    }

    /**
     * @return list<RecordedCount>
     */
    private function cyclesOfMergedTasks(): array
    {
        return array_values(array_filter(array_column($this->tasks(), 'cycles')));
    }

    private function isMergedInTheWeek(LoopPullRequest $pull): bool
    {
        $mergedAt = $pull->mergedAt();

        return $mergedAt instanceof DateTimeImmutable && $this->week->holds($mergedAt);
    }
}
