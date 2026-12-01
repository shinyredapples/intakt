<?php

declare(strict_types=1);

namespace Intakt\Plugin\WorkSource\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class OpenTask
{
    // Only waits written by an account that has write access now, or by Intakt's own App, each resolved to the tasks it stands for, because the report must not count a line an outsider wrote. The changes are the addresses of the open pull requests that close the task, so a reader can ask the stored review round of each.
    /**
     * @param list<TaskNumber> $waitsFor
     * @param list<TaskChange> $changes
     */
    public function __construct(
        public int $number,
        public string $title,
        public TaskPriority $priority,
        public array $waitsFor,
        public array $changes = [],
    ) {
    }
}
