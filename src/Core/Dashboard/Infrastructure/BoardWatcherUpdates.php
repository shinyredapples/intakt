<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Watcher\Contract\ListedHeadsMoved;
use Intakt\Core\Watcher\Contract\WatcherLineRecorded;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Contracts\Service\ResetInterface;

// The board's columns read what CI said of each head (red CI sends a card back to In review) and whether the owner approved the head their findings wait on, so a watch tick that wrote a state line or an owner's approval, or whose listing moved a head, pushes the board. Once the worker is done with the tick, not at each line, because the watcher writes its lines inside transactions and a push from inside one could show a state that is rolled back.
final class BoardWatcherUpdates implements ResetInterface
{
    private bool $moved = false;

    public function __construct(private readonly LiveBoardHeadline $headline)
    {
    }

    #[AsEventListener]
    public function noted(WatcherLineRecorded $line): void
    {
        $this->moved = $this->moved || in_array($line->kind, WatcherLines::ALL, true) || LedgerEventKind::OwnerApprovedHead === $line->kind;
    }

    // Because a moved head alone can end the owner's wait, and the watcher writes no state line for it.
    #[AsEventListener]
    public function listed(ListedHeadsMoved $moved): void
    {
        $this->moved = true;
    }

    // Also after a failed tick, because the lines it committed before it failed stay in the ledger.
    #[AsEventListener(WorkerMessageHandledEvent::class)]
    #[AsEventListener(WorkerMessageFailedEvent::class)]
    public function published(): void
    {
        if (!$this->moved) {
            return;
        }

        $this->moved = false;
        $this->headline->publishTheBoard();
    }

    // Because the worker resets its services after each message, once the two events above were dispatched, a line noted in one message is never published by another.
    public function reset(): void
    {
        $this->moved = false;
    }
}
