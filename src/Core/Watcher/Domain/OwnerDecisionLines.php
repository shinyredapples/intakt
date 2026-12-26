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

    // The newest one, or null. A line without its time is an older release's approval of one round, so it decides nothing about the head.
    public function standing(): ?OwnerHeadDecision
    {
        return array_last(array_filter(array_map($this->decisionIn(...), $this->lines)));
    }

    // The first ask of the head decides, because a later round of the head records none.
    public function ask(): ?ProtectedAsk
    {
        foreach ($this->lines as $position => $line) {
            $round = LedgerEventKind::OwnerAsked === $line->event->kind ? PayloadFields::of($line)->text('round') : null;

            if (null !== $round) {
                return new ProtectedAsk($round, $this->answerTo($round, array_slice($this->lines, $position + 1)));
            }
        }

        return null;
    }

    private function decisionIn(RecordedEvent $line): ?OwnerHeadDecision
    {
        $kind = match ($line->event->kind) {
            LedgerEventKind::OwnerApprovedHead => OwnerDecisionKind::Approval,
            LedgerEventKind::OwnerSentBackHead => OwnerDecisionKind::Changes,
            default => null,
        };
        $fields = PayloadFields::of($line);
        $decided = DateTimeImmutable::createFromFormat(DATE_ATOM, $fields->text('decided_at') ?? '', new DateTimeZone('UTC'));

        return null === $kind || false === $decided ? null : new OwnerHeadDecision($kind, $decided, $fields->text('note') ?? '');
    }

    // The standing decision answers the ask, also one given before it, because the owner decides about the head; an older release's approval answers only the round it names, and only after the ask.
    /**
     * @param list<RecordedEvent> $later
     */
    private function answerTo(string $round, array $later): ProtectedAskState
    {
        return match ($this->standing()?->kind) {
            OwnerDecisionKind::Approval => ProtectedAskState::Approved,
            OwnerDecisionKind::Changes => ProtectedAskState::SentBack,
            null => array_any($later, static fn (RecordedEvent $line): bool => LedgerEventKind::OwnerApprovedHead === $line->event->kind && $round === PayloadFields::of($line)->text('round')) ? ProtectedAskState::Approved : ProtectedAskState::Open,
        };
    }
}
