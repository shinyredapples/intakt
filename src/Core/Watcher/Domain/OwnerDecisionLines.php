<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Watcher\Contract\ProtectedAsk;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;

// What the ledger lines of one head say the owner decided there. In append order, because the watcher appends a decision only when it overrides the one before.
final readonly class OwnerDecisionLines
{
    /**
     * @param list<RecordedEvent> $lines
     */
    public function __construct(
        private array $lines,
    ) {
    }

    // The newest one that still counts, or null. A line without its time is an older release's approval of one round, so it decides nothing about the head. A void of another head can be given too, because it ends the approvals of every head that shows the same decision, and a send-back before such an approval then stands again.
    public function standing(?DateTimeImmutable $voidedElsewhereUntil = null): ?OwnerHeadDecision
    {
        return array_last(array_filter($this->decisions(), static fn (OwnerHeadDecision $decision): bool => !$decision->isVoidedBy($voidedElsewhereUntil)));
    }

    // Also one the owner replaced with an approval of the same head, because that approval may count for this head alone.
    public function newestSendBack(): ?OwnerHeadDecision
    {
        return array_last(array_filter($this->decisions(), static fn (OwnerHeadDecision $decision): bool => OwnerDecisionKind::Changes === $decision->kind));
    }

    // The first ask of the head decides, because a later round of the head records none.
    public function ask(): ?ProtectedAsk
    {
        $counting = $this->counting();

        foreach ($counting as $position => $line) {
            $round = LedgerEventKind::OwnerAsked === $line->event->kind ? PayloadFields::of($line)->text('round') : null;

            if (null !== $round) {
                return new ProtectedAsk($round, $this->answerTo($round, array_slice($counting, $position + 1)));
            }
        }

        return null;
    }

    public function askState(): ?ProtectedAskState
    {
        return $this->ask()->state ?? $this->standingState();
    }

    // The lines without the approvals the forge voided. An older release's approval goes with any void, because it names no time to compare, and the watcher records the owner's approval again with its time when it still counts.
    /**
     * @return list<RecordedEvent>
     */
    public function counting(): array
    {
        $until = $this->approvalsVoidedUntil();

        if (!$until instanceof DateTimeImmutable) {
            return $this->lines;
        }

        return array_values(array_filter($this->lines, fn (RecordedEvent $line): bool => !$this->isVoided($line, $until)));
    }

    // The latest moment and not the newest line's, because a void is never taken back.
    public function approvalsVoidedUntil(): ?DateTimeImmutable
    {
        $voids = array_filter($this->lines, static fn (RecordedEvent $line): bool => LedgerEventKind::OwnerApprovalsVoided === $line->event->kind);
        $moments = array_filter(array_map(fn (RecordedEvent $line): ?DateTimeImmutable => $this->momentIn($line, 'voided_until'), $voids));

        return [] === $moments ? null : max($moments);
    }

    /**
     * @return list<OwnerHeadDecision>
     */
    private function decisions(): array
    {
        return array_values(array_filter(array_map($this->decisionIn(...), $this->counting())));
    }

    private function standingState(): ?ProtectedAskState
    {
        return match ($this->standing()?->kind) {
            OwnerDecisionKind::Approval => ProtectedAskState::Approved,
            OwnerDecisionKind::Changes => ProtectedAskState::SentBack,
            null => null,
        };
    }

    private function decisionIn(RecordedEvent $line): ?OwnerHeadDecision
    {
        $kind = match ($line->event->kind) {
            LedgerEventKind::OwnerApprovedHead => OwnerDecisionKind::Approval,
            LedgerEventKind::OwnerSentBackHead => OwnerDecisionKind::Changes,
            default => null,
        };
        $decided = $this->momentIn($line, 'decided_at');

        return null === $kind || !$decided instanceof DateTimeImmutable ? null : new OwnerHeadDecision($kind, $decided, PayloadFields::of($line)->text('note') ?? '', PayloadFields::of($line)->text('review'));
    }

    private function momentIn(RecordedEvent $line, string $field): ?DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat(DATE_ATOM, PayloadFields::of($line)->text($field) ?? '', new DateTimeZone('UTC'));

        return false === $moment ? null : $moment;
    }

    private function isVoided(RecordedEvent $line, DateTimeImmutable $until): bool
    {
        return LedgerEventKind::OwnerApprovedHead === $line->event->kind && ($this->decisionIn($line)?->isVoidedBy($until) ?? true);
    }

    // The standing decision answers the ask, also one given before it, because the owner decides about the head; an older release's approval answers only the round it names, and only after the ask.
    /**
     * @param list<RecordedEvent> $later
     */
    private function answerTo(string $round, array $later): ProtectedAskState
    {
        return $this->standingState()
            ?? (array_any($later, static fn (RecordedEvent $line): bool => LedgerEventKind::OwnerApprovedHead === $line->event->kind && $round === PayloadFields::of($line)->text('round')) ? ProtectedAskState::Approved : ProtectedAskState::Open);
    }
}
