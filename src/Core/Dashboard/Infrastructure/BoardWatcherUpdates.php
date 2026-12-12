<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Watcher\Contract\WatcherLineRecorded;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Contracts\Service\ResetInterface;

// The board pushes again once the watch tick is done, as the project cards do, because red CI the watcher reads on a published pull request moves its card to In review without any round update.
final class BoardWatcherUpdates implements ResetInterface
{
    private bool $moved = false;

    public function __construct(private readonly LiveBoardHeadline $headline)
    {
    }

    #[AsEventListener]
    public function noted(WatcherLineRecorded $line): void
    {
        $this->moved = $this->moved || in_array($line->kind, WatcherLines::ALL, true);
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

    public function reset(): void
    {
        $this->moved = false;
    }
}
