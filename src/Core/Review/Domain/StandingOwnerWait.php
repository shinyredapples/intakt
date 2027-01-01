<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;

// The newest ledger line of a pull request or a held push with the place of its commit's first one, because the newest tells the state and the first the age.
final readonly class StandingOwnerWait
{
    public function __construct(
        public QueuedRequest $request,
        public TaskPriority $priority,
        public LedgerEventKind $newest,
        public int $since,
        public int $lastPosition,
    ) {
    }

    // A held push holds its place by its recorded wait alone, because a second line for the same place would count it twice.
    public function holdsAPlace(): bool
    {
        return in_array($this->newest, [LedgerEventKind::OwnerPlaceTaken, LedgerEventKind::PushApprovalAsked], true);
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

    // By priority, then age, because a newer request must not pass an older one of the same priority.
    public function goesBefore(self $other): bool
    {
        return [$this->priority->rank(), $this->since] < [$other->priority->rank(), $other->since];
    }
}
