<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

final readonly class MergedTasks
{
    // With the pull requests the forge no longer has under the project, because a merge among them is missing from the figures and the reader must be told.
    /**
     * @param list<MergedTask> $tasks
     */
    public function __construct(
        public array $tasks,
        public int $pullRequestsNotFound,
    ) {
    }

    public function count(): int
    {
        return count($this->tasks);
    }

    public function of(int $task): ?MergedTask
    {
        return array_find($this->tasks, static fn (MergedTask $merged): bool => $task === $merged->task);
    }

    // Null without a merged task, because an average of none is no zero.
    public function cyclesPerTask(): ?float
    {
        return [] === $this->tasks ? null : array_sum(array_column($this->tasks, 'cycles')) / count($this->tasks);
    }

    public function tokensPerTask(): ?TaskTokens
    {
        if ([] === $this->tasks) {
            return null;
        }

        $all = TaskTokens::sumOf(...array_column($this->tasks, 'tokens'));
        $average = (int) round($all->count / count($this->tasks));

        return $all->complete ? TaskTokens::counted($average) : TaskTokens::atLeast($average);
    }
}
