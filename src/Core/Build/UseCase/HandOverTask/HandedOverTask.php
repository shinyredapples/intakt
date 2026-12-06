<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Build\Contract\OutcomeCause;

// The pull request and its head are recorded with the hand-over but name no outcome, because a head a person pushed without a new build is still the same stop (#1572, D2).
final readonly class HandedOverTask
{
    public function __construct(
        public string $project,
        public int $task,
        public OutcomeCause $cause,
        public string $change,
        public string $head,
    ) {
    }

    // One lock per task, not per hand-over, because the newest build step that names the hand-over is read under it.
    public function lockName(): string
    {
        return 'task-hand-over-lock-'.self::hashed([$this->project, (string) $this->task]);
    }

    // The task's newest build step names the outcome, because only a new build can stop the task again (#1572, D2); the subject of both records and the comment's key share it.
    public function keyAfter(string $buildStep): string
    {
        return 'task-hand-over-'.self::hashed([$this->project, (string) $this->task, $buildStep]);
    }

    // Length-prefixed parts, so no project name can make the key of another task.
    /**
     * @param list<string> $parts
     */
    private static function hashed(array $parts): string
    {
        return hash('sha256', implode('', array_map(static fn (string $part): string => strlen($part).':'.$part, $parts)));
    }
}
