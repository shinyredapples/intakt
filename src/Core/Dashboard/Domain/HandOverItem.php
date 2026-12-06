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
        public bool $completed = false,
    ) {
    }

    // Once the hand-over has written its label and comment, because the card must not claim forge writes that failed (#1572, D3).
    public function asCompleted(): self
    {
        return new self($this->project, $this->task, $this->cause, $this->since, true);
    }
}
