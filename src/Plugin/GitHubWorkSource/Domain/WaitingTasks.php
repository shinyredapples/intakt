<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Domain;

// Every open task behind a task through the whole chain of `Waits for` lines, not only the direct ones, because docs/design/05-architecture/03-choosing-work.md step 5 ranks the work on open pull requests by it. A wait on any open pull request of a task stands for that task, not only on its first one, and a task never counts as waiting on itself.
final readonly class WaitingTasks
{
    /**
     * @param list<QueuedIssue>     $open
     * @param array<int, list<int>> $pullRequests
     *
     * @return array<int, int>
     */
    public static function behind(array $open, array $pullRequests): array
    {
        $waitedOnBy = [];
        foreach ($open as $task) {
            foreach ($task->waitsFor() as $number) {
                foreach (self::tasksOf($number, $pullRequests) as $target) {
                    $waitedOnBy[$target][] = $task->number();
                }
            }
        }

        $counts = [];
        foreach ($open as $task) {
            $counts[$task->number()] = self::countBehind($task->number(), $waitedOnBy);
        }

        return $counts;
    }

    /**
     * @param array<int, list<int>> $pullRequests
     *
     * @return list<int>
     */
    private static function tasksOf(int $number, array $pullRequests): array
    {
        $tasks = array_keys(array_filter($pullRequests, static fn (array $ofTask): bool => in_array($number, $ofTask, true)));

        return [] === $tasks ? [$number] : $tasks;
    }

    // Each task once, also along a wait cycle, so a cycle ends the walk.
    /**
     * @param array<int, list<int>> $waitedOnBy
     */
    private static function countBehind(int $task, array $waitedOnBy): int
    {
        $seen = [$task => true];
        $next = [$task];
        while ([] !== $next) {
            foreach ($waitedOnBy[array_pop($next)] ?? [] as $waiting) {
                if (!isset($seen[$waiting])) {
                    $seen[$waiting] = true;
                    $next[] = $waiting;
                }
            }
        }

        return count($seen) - 1;
    }
}
