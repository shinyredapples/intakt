<?php

declare(strict_types=1);

namespace Intakt\Plugin\WorkSource\Contract;

final readonly class Task
{
    // The open pull request is read from the forge, by the task's branch and by closing keyword, in the tick that queues the task, never remembered, so a task that has one is a rework of it, never a fresh build. Its head branch travels with it, because two pull requests against different bases can share one head, and a rework is built on that head. Normal unless given, because a task without a priority label is normal work.
    public function __construct(
        public int $number,
        public string $title,
        public ?int $reworkOf,
        public ?string $reworkBranch,
        public TaskPriority $priority = TaskPriority::Normal,
    ) {
    }

    public function isUrgent(): bool
    {
        return TaskPriority::Urgent === $this->priority;
    }
}
