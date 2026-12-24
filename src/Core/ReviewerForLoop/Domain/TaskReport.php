<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

final readonly class TaskReport
{
    // Builds and send-backs as the task number of each, because the report needs nothing else of them.
    /**
     * @param list<int>          $builds
     * @param list<int>          $sendBacks
     * @param list<TaskHandOver> $handOvers
     */
    public function __construct(
        public Week $week,
        private array $builds,
        private array $sendBacks,
        private array $handOvers,
        public MergedTasks $merged,
    ) {
    }

    /**
     * @return list<TaskOutcomes>
     */
    public function tasks(): array
    {
        $builds = array_count_values($this->builds);
        $sendBacks = array_count_values($this->sendBacks);

        return array_map(fn (int $task): TaskOutcomes => new TaskOutcomes(
            $task,
            $builds[$task] ?? 0,
            $sendBacks[$task] ?? 0,
            $this->byCause(array_filter($this->handOvers, static fn (TaskHandOver $handOver): bool => $task === $handOver->task)),
            $this->merged->of($task),
        ), $this->taskNumbers());
    }

    public function builds(): int
    {
        return count($this->builds);
    }

    public function sendBacks(): int
    {
        return count($this->sendBacks);
    }

    /**
     * @return array<string, int>
     */
    public function handOversByCause(): array
    {
        return $this->byCause($this->handOvers);
    }

    /**
     * @param array<int, TaskHandOver> $handOvers
     *
     * @return array<string, int>
     */
    private function byCause(array $handOvers): array
    {
        $counts = array_count_values(array_column($handOvers, 'cause'));
        ksort($counts);

        return $counts;
    }

    // A merged task too, because its last build can lie in an earlier week.
    /**
     * @return list<int>
     */
    private function taskNumbers(): array
    {
        $numbers = array_unique([...$this->builds, ...$this->sendBacks, ...array_column($this->handOvers, 'task'), ...array_column($this->merged->tasks, 'task')]);
        sort($numbers);

        return $numbers;
    }
}
