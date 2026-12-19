<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\UseCase\Land\Land;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

// Every release and every take of the slot goes through here inside the caller's transaction, so the ledger line, the slot's next holder and its queued landing job commit together or not at all.
final readonly class LandingTurns
{
    public function __construct(
        private LandingSlots $slots,
        private Ledger $ledger,
        private MessageBusInterface $commands,
        private ClockInterface $clock,
    ) {
    }

    // Takes the change's head out of the queue; when it held the slot, the oldest ready head takes it next. The head is matched only when named, so a release that read an older holder leaves a newer one alone. The slot is written before anything else, because on SQLite only the write lock of the first write keeps another release out until the commit.
    public function release(ChangeHead $released, LandingRelease $why): bool
    {
        $holder = $this->slots->holderOf($released->project);
        if (!$holder instanceof LandingSlot || $holder->change !== $released->change || !$this->slots->free($released->project, $released->change, $released->head ?? $holder->head)) {
            return $this->slots->forget($released->project, $released->change, $released->head);
        }

        $this->handOnFreed(new ChangeHead($released->project, $released->change, $holder->head), $why);

        return true;
    }

    // Runs inside the caller's transaction that freed the slot, so the release, its ledger line and the next holder's take commit together or not at all.
    public function handOnFreed(ChangeHead $freed, LandingRelease $why): void
    {
        $this->slots->forget($freed->project, $freed->change, $freed->head);
        $this->record(LedgerEventKind::LandingSlotReleased, $freed->project, ['change' => $freed->change, 'head' => (string) $freed->head, 'reason' => $why->value]);
        $this->giveToTheOldest($freed->project);
    }

    // Queued in the transaction that took the slot, because the Doctrine transport writes on the same connection, so a worker killed at any point leaves either a free slot or a holder with its landing job queued.
    public function giveToTheOldest(string $project): void
    {
        $this->slots->open($project);
        $oldest = array_first($this->slots->waiting($project));
        if (!$oldest instanceof ReadyHead || !$this->slots->take($oldest, $this->clock->now())) {
            return;
        }

        $this->record(LedgerEventKind::LandingSlotTaken, $project, ['change' => $oldest->change, 'head' => $oldest->head]);
        $this->commands->dispatch(new Land($project, $oldest->change, $oldest->head));
    }

    // Thrown rather than returned, because a transaction that committed a slot change without its ledger line would leave the board and the history disagreeing.
    /**
     * @param array<string, string> $fields
     */
    public function record(LedgerEventKind $kind, string $project, array $fields): void
    {
        $appended = $this->ledger->append(new LedgerEvent($kind, json_encode(['project' => $project, ...$fields], JSON_THROW_ON_ERROR), $project));
        if (!$appended->succeeded()) {
            throw LandingNotRecorded::of($kind, (string) $appended->failure);
        }
    }
}
