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

// Run inside LandingSlots::inTurnOf so the ledger, new holder and queued job commit together.
final readonly class LandingTurns
{
    public function __construct(
        private LandingSlots $slots,
        private Ledger $ledger,
        private MessageBusInterface $commands,
        private ClockInterface $clock,
    ) {
    }

    // A caller naming a head must leave a replacement alone. Releasing the holder promotes the oldest waiter.
    public function release(ChangeHead $released, LandingRelease $why): bool
    {
        $holder = $this->slots->holderOf($released->project);
        if (!$holder instanceof LandingSlot || $holder->change !== $released->change || !$this->slots->free($released->project, $released->change, $released->head ?? $holder->head)) {
            return $this->slots->forget($released->project, $released->change, $released->head);
        }

        $this->handOnFreed(new ChangeHead($released->project, $released->change, $holder->head), $why);

        return true;
    }

    // A stale observation must leave even the same head alone if it has since taken a new turn.
    public function releaseTurn(LandingSlot $read, LandingRelease $why): bool
    {
        if (!$this->slots->freeTurn($read->project, $read->turn)) {
            return false;
        }

        $this->handOnFreed(new ChangeHead($read->project, (string) $read->change, $read->head), $why);

        return true;
    }

    // The release, ledger entry and next take must commit together.
    public function handOnFreed(ChangeHead $freed, LandingRelease $why): void
    {
        $this->slots->forget($freed->project, $freed->change, $freed->head);
        $this->record(LedgerEventKind::LandingSlotReleased, $freed->project, ['change' => $freed->change, 'head' => (string) $freed->head, 'reason' => $why->value]);
        $this->giveToTheOldest($freed->project);
    }

    // Doctrine queues on this connection, so a crash cannot leave a holder without a job.
    public function giveToTheOldest(string $project): void
    {
        $oldest = array_first($this->slots->waiting($project));
        $turn = $oldest instanceof ReadyHead ? $this->slots->take($oldest, $this->clock->now()) : null;
        if (!$oldest instanceof ReadyHead || null === $turn) {
            return;
        }

        $this->record(LedgerEventKind::LandingSlotTaken, $project, ['change' => $oldest->change, 'head' => $oldest->head]);
        $this->commands->dispatch(new Land($project, $oldest->change, $oldest->head, $turn));
    }

    // Throw to roll back a slot change that the ledger failed to record.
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
