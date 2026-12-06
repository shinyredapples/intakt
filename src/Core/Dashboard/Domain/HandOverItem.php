<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\OutcomeCause;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class HandOverItem
{
    // Null until the hand-over's completion row is recorded, because only then are the label and the comment written (#4504, D3).
    public function __construct(
        public string $project,
        public int $task,
        public OutcomeCause $cause,
        public DateTimeImmutable $since,
        public ?DateTimeImmutable $completedAt = null,
    ) {
    }

    public function completed(DateTimeImmutable $at): self
    {
        return new self($this->project, $this->task, $this->cause, $this->since, $this->completedAt ?? $at);
    }
}
