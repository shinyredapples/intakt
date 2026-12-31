<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;

// What the newest ledger line of one pull request says of its head's wait, and where that head first joined.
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

    // By priority, then age.
    public function goesBefore(self $other): bool
    {
        return [$this->priority->rank(), $this->since] < [$other->priority->rank(), $other->since];
    }
}
