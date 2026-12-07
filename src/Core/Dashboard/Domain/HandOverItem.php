<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\OutcomeCause;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class HandOverItem
{
    public function __construct(
        public string $project,
        public int $task,
        public OutcomeCause $cause,
        public DateTimeImmutable $since,
        // Null until the hand-over's completion row is recorded, because only that row confirms the label and the comment (#4504, D3).
        public ?DateTimeImmutable $completedAt = null,
    ) {
    }

    public function completed(DateTimeImmutable $at): self
    {
        return new self($this->project, $this->task, $this->cause, $this->since, $this->completedAt ?? $at);
    }
}
