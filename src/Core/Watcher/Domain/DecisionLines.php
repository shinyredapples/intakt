<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// What the ledger lines of one pull request say of the decisions its heads show and of the questions asked about them. In append order, because a head's answer counts for a decision only from its first question on.
final readonly class DecisionLines
{
    /**
     * @param list<RecordedEvent> $lines
     */
    public function __construct(
        private array $lines,
    ) {
    }

    // Null while the head was never read, because that differs from a head that shows nothing; the newest reading counts.
    /**
     * @return ?list<string>
     */
    public function shownAt(string $head): ?array
    {
        $shown = null;

        foreach ($this->lines as $line) {
            if (LedgerEventKind::OwnerDecisionsShown === $line->event->kind && $head === PayloadFields::of($line)->text('head')) {
                $shown = $this->shownIn($line);
            }
        }

        return $shown;
    }

    public function isAsked(string $decision): bool
    {
        return array_any($this->lines, fn (RecordedEvent $line): bool => $this->asks($line, $decision));
    }

    // False for a head that shows nothing, because no question covers it.
    /**
     * @param list<string> $decisions
     */
    public function areAllAsked(array $decisions): bool
    {
        return [] !== $decisions && array_all($decisions, $this->isAsked(...));
    }

    // The head the question named and every head read as keeping the decision since, because the owner answers on whichever the pull request shows then; a head read before the question was answered for itself alone.
    /**
     * @return list<string>
     */
    public function answeringHeadsOf(string $decision): array
    {
        $heads = [];

        foreach ($this->lines as $line) {
            $isKept = [] !== $heads && LedgerEventKind::OwnerDecisionsShown === $line->event->kind && in_array($decision, $this->shownIn($line), true);

            if ($isKept || $this->asks($line, $decision)) {
                $heads[] = PayloadFields::of($line)->text('head') ?? '';
            }
        }

        return array_values(array_unique($heads));
    }

    /**
     * @return list<string>
     */
    private function shownIn(RecordedEvent $line): array
    {
        $payload = json_decode($line->event->payload, true);
        $decisions = is_array($payload) && is_array($payload['decisions'] ?? null) ? $payload['decisions'] : [];

        return array_values(array_filter($decisions, is_string(...)));
    }

    private function asks(RecordedEvent $line, string $decision): bool
    {
        return LedgerEventKind::OwnerAsked === $line->event->kind && $decision === PayloadFields::of($line)->text('decision');
    }
}
