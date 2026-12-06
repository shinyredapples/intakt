<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Domain;

// Work that finishes an open pull request goes before work that starts a task, also an urgent one, and within one priority a rework of a sent back head goes before a merge of main, and that before the other work on the pull request, because docs/design/05-architecture/03-choosing-work.md step 5 fixes it; a missing due date sorts last.
final readonly class QueueOrder
{
    /**
     * @param list<QueuedIssue>               $tasks
     * @param array<int, OpenPullRequestWork> $kinds
     *
     * @return list<QueuedIssue>
     */
    public static function of(array $tasks, array $kinds): array
    {
        usort($tasks, static fn (QueuedIssue $a, QueuedIssue $b): int => self::key($a, $kinds) <=> self::key($b, $kinds));

        return $tasks;
    }

    /**
     * @param array<int, OpenPullRequestWork> $kinds
     *
     * @return array{int, int, int, int, int}
     */
    private static function key(QueuedIssue $task, array $kinds): array
    {
        return [
            isset($kinds[$task->number()]) ? 0 : 1,
            $task->priority()->rank(),
            ($kinds[$task->number()] ?? null)?->rank() ?? 0,
            $task->milestoneDue()?->getTimestamp() ?? PHP_INT_MAX,
            $task->number(),
        ];
    }
}
