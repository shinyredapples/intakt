<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Ledger\Contract\PayloadFields;

// The pull request and its head are recorded with the hand-over but name no outcome, because a head a person pushed without a new build is still the same stop (#1572, D2).
final readonly class HandedOverTask
{
    public function __construct(
        public string $project,
        public int $task,
        public OutcomeCause $cause,
        public string $change,
        public string $head,
        // Null when the caller stops the task now, because only an earlier stop can be older than a build; else the task's newest build step at that stop, empty before any.
        public ?string $stoppedAfter = null,
    ) {
    }

    public function after(string $buildStep): self
    {
        return clone($this, ['stoppedAfter' => $buildStep]);
    }

    public function stoppedNow(): self
    {
        return clone($this, ['stoppedAfter' => null]);
    }

    // True when an earlier stop was followed by a build step, because a person then let the task go on and that stop is over.
    public function isBuiltOnSince(string $newestBuildStep): bool
    {
        return null !== $this->stoppedAfter && $newestBuildStep !== $this->stoppedAfter;
    }

    // One reading of which build steps are the task's, because the key and the age of a stop must agree on it.
    public function isBuiltBy(PayloadFields $step): bool
    {
        return $this->project === $step->text('project') && (string) $this->task === $step->text('task');
    }

    // One lock per task, not per hand-over, because the newest build step that names the hand-over is read under it.
    public function lockName(): string
    {
        return 'task-hand-over-lock-'.$this->hashed([$this->project, (string) $this->task]);
    }

    // The task's newest build step names the outcome, because only a new build can stop the task again (#1572, D2); the subject of both records and the comment's key share it.
    public function keyAfter(string $buildStep): string
    {
        return 'task-hand-over-'.$this->hashed([$this->project, (string) $this->task, $buildStep]);
    }

    // Length-prefixed parts, so no project name can make the key of another task.
    /**
     * @param list<string> $parts
     */
    private function hashed(array $parts): string
    {
        return hash('sha256', implode('', array_map(static fn (string $part): string => strlen($part).':'.$part, $parts)));
    }
}
