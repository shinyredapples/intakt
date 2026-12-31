<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;

// The newest ledger line of a pull request with the place of its head's first one, because the newest tells the state and the first the age.
final readonly class StandingOwnerWait
{
    public function __construct(
        public ListedHead $head,
        public TaskPriority $priority,
        public LedgerEventKind $newest,
        public int $since,
    ) {
    }

    public function holdsAPlace(): bool
    {
        return LedgerEventKind::OwnerPlaceTaken === $this->newest;
    }

    public function isQueued(): bool
    {
        return LedgerEventKind::OwnerWaitQueued === $this->newest;
    }

    public function hasEnded(): bool
    {
        return LedgerEventKind::OwnerWaitEnded === $this->newest;
    }

    public function withPriority(TaskPriority $priority): self
    {
        return clone($this, ['priority' => $priority]);
    }

    // By priority, then age, because a newer head must not pass an older one of the same priority.
    public function goesBefore(self $other): bool
    {
        return [$this->priority->rank(), $this->since] < [$other->priority->rank(), $other->since];
    }
}
