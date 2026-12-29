<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Contract\MergeLeftUnlanded;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingAttempt;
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
        private LandingOrder $order,
        private Ledger $ledger,
        private MessageBusInterface $commands,
        private ClockInterface $clock,
        private LandingJobLocks $locks,
    ) {
    }

    // A caller naming a head must leave a replacement alone. Releasing the holder promotes the next waiter. Thrown during its push, because the next holder must not start before the push ended and the caller has to come back.
    /**
     * @throws LandingJobBusy
     */
    public function release(ChangeHead $released, LandingRelease $why): bool
    {
        $holder = $this->slots->holderOf($released->project);
        if ($holder?->change === $released->change && $this->locks->isPushing($released->project)) {
            throw LandingJobBusy::whilePushing($released->project);
        }

        if (!$holder instanceof LandingSlot || $holder->change !== $released->change || !$this->slots->free($released->project, $released->change, $released->head ?? $holder->head)) {
            return $this->slots->forget($released->project, $released->change, $released->head);
        }

        $this->handOnFreed($holder, $why);

        return true;
    }

    // A stale observation must leave even the same head alone if it has since taken a new turn. The holder is read again, because the turn may have recorded its merge since. A turn that pushes right now is left for the next check.
    public function releaseTurn(LandingSlot $read, LandingRelease $why): bool
    {
        $holder = $this->slots->holderOf($read->project);
        if ($holder?->turn !== $read->turn || $this->locks->isPushing($read->project) || !$this->slots->freeTurn($read->project, $read->turn)) {
            return false;
        }

        $this->handOnFreed($holder, $why);

        return true;
    }

    // The release, ledger entry, review of a merge that did not land and next take must commit together. The slot is the holder as read before it was freed.
    public function handOnFreed(LandingSlot $freed, LandingRelease $why): void
    {
        $change = (string) $freed->change;
        $this->slots->forget($freed->project, $change, $freed->head);
        $this->record(LedgerEventKind::LandingSlotReleased, $freed->project, ['change' => $change, 'head' => (string) $freed->head, 'reason' => $why->value]);
        $merged = $freed->mergeOfThisTurn();
        if (null !== $merged && LandingRelease::Merged !== $why) {
            $this->commands->dispatch(new MergeLeftUnlanded($freed->project, $change, $merged));
        }

        $this->giveToTheNext($freed->project);
    }

    // Doctrine queues on this connection, so a crash cannot leave a holder without a job.
    public function giveToTheNext(string $project): void
    {
        $next = array_first($this->order->blockersFirst($this->slots->waiting($project)));
        $turn = $next instanceof ReadyHead ? $this->slots->take($next, $this->clock->now()) : null;
        if (!$next instanceof ReadyHead || null === $turn) {
            return;
        }

        $this->record(LedgerEventKind::LandingSlotTaken, $project, ['change' => $next->change, 'head' => $next->head]);
        $this->commands->dispatch(new Land($project, $next->change, $next->head, $turn));
    }

    // The commit the reviewers saw, from the line that recorded its merge of main, because the turn may have ended before main answered and the slot then no longer names it. Only the line of the turn that landed counts, because a merge an earlier turn left unlanded is reviewed and handed over as a head of its own.
    public function reviewedHeadOf(LandingAttempt $landed): string
    {
        $prepared = $this->headsByMerge($this->ledger->readOfKindsMentioning(new Mentions($landed->head), LedgerEventKind::LandingMergePrepared));

        return $prepared[$this->mergeKeyOf($landed)] ?? $landed->head;
    }

    // reviewedHeadOf() for many landings of one project from one read, because a search of the ledger for each would grow with the project's history.
    /**
     * @param list<LandingAttempt> $landed
     *
     * @return list<string>
     */
    public function reviewedHeadsIn(string $project, array $landed): array
    {
        $prepared = $this->headsByMerge($this->ledger->readOfKindAbout(LedgerEventKind::LandingMergePrepared, $project));

        return array_map(fn (LandingAttempt $attempt): string => $prepared[$this->mergeKeyOf($attempt)] ?? $attempt->head, $landed);
    }

    // Thrown, so a slot change the ledger failed to record rolls back.
    /**
     * @param array<string, int|string> $fields
     */
    public function record(LedgerEventKind $kind, string $project, array $fields): void
    {
        $appended = $this->ledger->append(new LedgerEvent($kind, json_encode(['project' => $project, ...$fields], JSON_THROW_ON_ERROR), $project));
        if (!$appended->succeeded()) {
            throw LandingNotRecorded::of($kind, (string) $appended->failure);
        }
    }

    /**
     * @return array<string, string>
     */
    private function headsByMerge(RecordedEvents $prepared): array
    {
        $heads = [];
        foreach ($prepared as $recorded) {
            $fields = PayloadFields::of($recorded);
            $head = $fields->text('head');
            if (null !== $head) {
                $heads[serialize([$fields->text('project'), $fields->text('change'), $fields->text('merged'), $fields->number('turn')])] ??= $head;
            }
        }

        return $heads;
    }

    private function mergeKeyOf(LandingAttempt $landed): string
    {
        return serialize([$landed->project, $landed->change, $landed->head, $landed->turn]);
    }
}
