<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// The task's newest build step names the outcome that is handed over, not the head or the pull request, because only a new build by Intakt makes a new outcome that needs its own comment and Needs-you item, and a head a person pushed at the limit is no such build (#4504, D2). A null build step is a row written before items named it, kept so its old key still finds its completion and its comment.
final readonly class HandedOverTask
{
    public function __construct(
        public string $project,
        public int $task,
        public OutcomeCause $cause,
        public string $change,
        public string $head,
        public ?string $buildStep,
    ) {
    }

    // Null for a row that lacks a field or whose fields do not make its own subject, because such a row was not written by HandOverTask.
    public static function recordedIn(RecordedEvent $recorded): ?self
    {
        $payload = PayloadFields::of($recorded);
        $project = $payload->text('project');
        $task = $payload->text('task');
        $cause = OutcomeCause::tryFrom((string) $payload->text('cause'));
        $change = $payload->text('change');
        $head = $payload->text('head');

        if (null === $project || null === $task || !ctype_digit($task) || !$cause instanceof OutcomeCause || null === $change || null === $head) {
            return null;
        }

        $handOver = new self($project, (int) $task, $cause, $change, $head, $payload->text('build_step'));

        return $handOver->key() === $recorded->event->subject ? $handOver : null;
    }

    // Length-prefixed parts, so no project name or address can make the key of another hand-over; the subject of both records and the comment's key share it. A row without a build step keeps the head-based key it was written under.
    public function key(): string
    {
        $parts = null === $this->buildStep
            ? [$this->project, (string) $this->task, $this->change, $this->head]
            : [$this->project, (string) $this->task, $this->buildStep];

        return 'task-hand-over-'.self::hashOf($parts);
    }

    // One per task, not per key, because every hand-over of a task decides against the same rows: the task's newest build step and the hand-over recorded since.
    public function lockName(): string
    {
        return 'task-hand-over-lock-'.self::hashOf([$this->project, (string) $this->task]);
    }

    public function keyedOn(string $buildStep): self
    {
        return clone($this, ['buildStep' => $buildStep]);
    }

    /**
     * @param list<string> $parts
     */
    private static function hashOf(array $parts): string
    {
        return hash('sha256', implode('', array_map(static fn (string $part): string => strlen($part).':'.$part, $parts)));
    }
}
