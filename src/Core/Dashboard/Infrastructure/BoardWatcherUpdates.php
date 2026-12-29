<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Watcher\Contract\ListedHeadsChanged;
use Intakt\Core\Watcher\Contract\WatcherLineRecorded;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Contracts\Service\ResetInterface;

// The board's columns read what CI said of each head (red CI sends a card back to In review), so a watch tick that wrote a state line pushes the board. Once the worker is done with the tick, not at each line, because the watcher writes its lines inside transactions and a push from inside one could show a state that is rolled back.
final class BoardWatcherUpdates implements ResetInterface
{
    // An owner's approval or send-back is no state line (the views that show the watcher's state ignore it), but either ends a card's wait on the owner, and a voided approval brings the wait back, so each moves the card as well; a measured check changes the status line's check times (#5282).
    private const array BOARD_LINES = [...WatcherLines::ALL, LedgerEventKind::OwnerApprovedHead, LedgerEventKind::OwnerSentBackHead, LedgerEventKind::OwnerApprovalsVoided, ...LedgerReviewPages::CHECK_DURATIONS];

    private bool $moved = false;

    public function __construct(private readonly LiveBoardHeadline $headline)
    {
    }

    #[AsEventListener]
    public function noted(WatcherLineRecorded $line): void
    {
        $this->moved = $this->moved || in_array($line->kind, self::BOARD_LINES, true);
    }

    // A replacement head can end a card's wait on the owner without any watcher line, so a listing that moved a head pushes the board too.
    #[AsEventListener(ListedHeadsChanged::class)]
    public function listed(): void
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
