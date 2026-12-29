<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// What the ledger lines of one pull request say of the decisions its heads show and of the questions asked about them. In append order, because a head's approval counts for a decision only from the head its first question named on.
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
     * @return ?list<PayloadFields>
     */
    public function readAt(string $head): ?array
    {
        $reading = $this->readingOf($head);

        return $reading instanceof RecordedEvent ? $this->entriesIn($reading) : null;
    }

    /**
     * @return ?list<string>
     */
    public function shownAt(string $head): ?array
    {
        $reading = $this->readingOf($head);

        return $reading instanceof RecordedEvent ? $this->shownIn($reading) : null;
    }

    public function isByDependencyBot(string $head): bool
    {
        $reading = $this->readingOf($head);

        return $reading instanceof RecordedEvent && OutcomeCause::DependencyBot->value === PayloadFields::of($reading)->text('author');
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

    // The head the question named and every head first read as keeping the decision after it, because the owner answers on whichever the pull request shows then; a head read before the question was approved for itself alone.
    /**
     * @return list<string>
     */
    public function headsWhoseApprovalCarries(string $decision): array
    {
        $question = $this->questionAbout($decision);
        $from = $this->postedAt($decision);
        if (!$question instanceof RecordedEvent || null === $from) {
            return [];
        }

        $named = $this->headOf($question);

        return array_values(array_filter($this->headsKeeping($decision), fn (string $head): bool => $head === $named || $this->firstReadingOf($head, $decision) > $from));
    }

    // Beside the heads that keep the decision every head the owner sent back before Intakt could read it, because what it showed is unknown and an older approval must not carry past it.
    /**
     * @return list<string>
     */
    public function headsWhoseSendBackCounts(string $decision): array
    {
        $unread = array_filter($this->lines, fn (RecordedEvent $line): bool => $this->sendsBack($line) && !$this->readingOf($this->headOf($line)) instanceof RecordedEvent);

        return array_values(array_unique([...$this->headsKeeping($decision), ...array_map($this->headOf(...), $unread)]));
    }

    public function isSentBackAfterItsQuestion(string $decision): bool
    {
        $from = $this->postedAt($decision);
        $heads = $this->headsWhoseSendBackCounts($decision);

        return null !== $from && array_any($this->lines, fn (RecordedEvent $line, int $position): bool => $position > $from && $this->sendsBack($line) && in_array($this->headOf($line), $heads, true));
    }

    /**
     * @return list<string>
     */
    public function headsKeeping(string $decision): array
    {
        $showing = array_filter($this->lines, fn (RecordedEvent $line): bool => $this->reads($line) && in_array($decision, $this->shownIn($line), true));

        return array_values(array_unique(array_map($this->headOf(...), $showing)));
    }

    private function questionAbout(string $decision): ?RecordedEvent
    {
        return array_find($this->lines, fn (RecordedEvent $line): bool => $this->asks($line, $decision));
    }

    // The place of the question's own line, or of the first reading of the head it named when it was posted by an earlier pass whose record failed, because the owner may have answered between that pass and the line. Null while nothing was asked.
    private function postedAt(string $decision): ?int
    {
        $question = $this->questionAbout($decision);

        return $question instanceof RecordedEvent && PayloadFields::of($question)->has('posted_earlier')
            ? $this->firstReadingOf($this->headOf($question), $decision)
            : array_find_key($this->lines, fn (RecordedEvent $line): bool => $this->asks($line, $decision));
    }

    private function readingOf(string $head): ?RecordedEvent
    {
        return array_last(array_filter($this->lines, fn (RecordedEvent $line): bool => $this->reads($line) && $head === $this->headOf($line)));
    }

    private function reads(RecordedEvent $line): bool
    {
        return LedgerEventKind::OwnerDecisionsShown === $line->event->kind;
    }

    private function sendsBack(RecordedEvent $line): bool
    {
        return LedgerEventKind::OwnerSentBackHead === $line->event->kind;
    }

    private function headOf(RecordedEvent $line): string
    {
        return PayloadFields::of($line)->text('head') ?? '';
    }

    private function firstReadingOf(string $head, string $decision): ?int
    {
        return array_find_key($this->lines, fn (RecordedEvent $line): bool => $this->reads($line) && $head === $this->headOf($line) && in_array($decision, $this->shownIn($line), true));
    }

    /**
     * @return list<PayloadFields>
     */
    private function entriesIn(RecordedEvent $line): array
    {
        return PayloadFields::of($line)->each('decisions');
    }

    /**
     * @return list<string>
     */
    private function shownIn(RecordedEvent $line): array
    {
        return array_map(static fn (PayloadFields $entry): string => $entry->text('decision') ?? '', $this->entriesIn($line));
    }

    private function asks(RecordedEvent $line, string $decision): bool
    {
        return LedgerEventKind::OwnerAsked === $line->event->kind && $decision === PayloadFields::of($line)->text('decision');
    }
}
