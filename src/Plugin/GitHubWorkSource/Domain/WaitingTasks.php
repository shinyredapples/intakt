<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Domain;

use Closure;

// Every open task behind a task through the whole chain of `Waits for` lines, not only the direct ones, because docs/design/05-architecture/03-choosing-work.md step 5 ranks the work on open pull requests by it. The caller says which tasks each wait stands for, so the ranking counts exactly the waits that hold the task, and a task never counts as waiting on itself.
final readonly class WaitingTasks
{
    /**
     * @param list<QueuedIssue>                       $open
     * @param Closure(QueuedIssue, int): list<int>    $standsFor
     *
     * @return array<int, int>
     */
    public static function behind(array $open, Closure $standsFor): array
    {
        $waitedOnBy = [];
        foreach ($open as $task) {
            foreach ($task->waitsFor() as $number) {
                foreach ($standsFor($task, $number) as $target) {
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
