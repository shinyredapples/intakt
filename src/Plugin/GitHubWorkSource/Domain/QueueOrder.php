<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Domain;

// Work that finishes an open pull request goes before work that starts a task, also an urgent one, because docs/design/05-architecture/03-choosing-work.md step 5 fixes it. Within one priority, work on an open pull request goes by its kind (a rework of a sent-back head, then a merge of main, then other work), then by the open tasks waiting on it, never by milestone; a task not started yet goes by its milestone's due date, a missing one last.
final readonly class QueueOrder
{
    /**
     * @param list<QueuedIssue>               $tasks
     * @param array<int, OpenPullRequestWork> $kinds   the kind of work of each task with an open pull request
     * @param array<int, int>                 $waiting the open tasks behind each task
     *
     * @return list<QueuedIssue>
     */
    public static function of(array $tasks, array $kinds, array $waiting): array
    {
        usort($tasks, static fn (QueuedIssue $a, QueuedIssue $b): int => self::key($a, $kinds, $waiting) <=> self::key($b, $kinds, $waiting));

        return $tasks;
    }

    /**
     * @param array<int, OpenPullRequestWork> $kinds
     * @param array<int, int>                 $waiting
     *
     * @return array{int, int, int, int, int, int}
     */
    private static function key(QueuedIssue $task, array $kinds, array $waiting): array
    {
        $kind = $kinds[$task->number()] ?? null;
        if (!$kind instanceof OpenPullRequestWork) {
            return [1, $task->priority()->rank(), 0, $task->milestoneDue()?->getTimestamp() ?? PHP_INT_MAX, 0, $task->number()];
        }

        return [0, $task->priority()->rank(), $kind->rank(), 0, -($waiting[$task->number()] ?? 0), $task->number()];
    }
}
