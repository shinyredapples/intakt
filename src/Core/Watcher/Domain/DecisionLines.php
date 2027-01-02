<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ProtectedAsk;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;

// What the ledger lines of one pull request say of the decisions its heads show, of the questions asked about them and of the owner's answers. In append order, because a head's approval counts for a decision only from the head its first question named on.
final readonly class DecisionLines
{
    private CleanMerges $merges;

    /**
     * @param list<RecordedEvent> $lines
     */
    public function __construct(
        private array $lines,
    ) {
        $this->merges = CleanMerges::in($lines);
    }

    // The heads main was merged into cleanly before this one, the newest first and through every such merge in a row, because main can be merged in again before the owner answers. Only to the first that shows something the head before it did not, because nobody was asked about that.
    /**
     * @return list<string>
     */
    public function headsKeptSince(string $head): array
    {
        $heads = [];

        while (null !== $head = $this->merges->headKeptBy($head)) {
            $heads[] = $head;
        }

        return $heads;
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

        return $reading instanceof RecordedEvent ? $this->digestsIn($reading) : null;
    }

    // Null while the head was never read, because what it changes is then unknown.
    /**
     * @return ?list<string>
     */
    public function dependencyDecisionsAt(string $head): ?array
    {
        $shown = $this->shownAt($head);

        return null === $shown ? null : array_values(array_filter($shown, static fn (string $decision): bool => str_starts_with($decision, OutcomeCause::DependencyChange->value.':')));
    }

    public function involvesOwner(string $head): bool
    {
        $own = $this->answersOn($head);

        return $own->standing() instanceof OwnerHeadDecision || $own->ask() instanceof ProtectedAsk;
    }

    public function mayAVerdictAskAt(string $head): bool
    {
        return array_any($this->shownAt($head) ?? [], static fn (string $decision): bool => str_starts_with($decision, OutcomeCause::ProtectedPaths->value.':'))
            && !$this->isByDependencyBot($head)
            && !$this->involvesOwner($head);
    }

    public function isByDependencyBot(string $head): bool
    {
        $reading = $this->readingOf($head);

        return $reading instanceof RecordedEvent && OutcomeCause::DependencyBot->value === PayloadFields::of($reading)->text('author');
    }

    // Whether a question about the decision covers this head: one that names its digest, or one a clean merge of main brought here. Not one about another head that only shares a digest with a merge of this one, because its answer does not count here and the owner would never be asked.
    public function isAskedAt(string $head, string $decision): bool
    {
        return $this->questionFor($head, $decision) instanceof RecordedEvent;
    }

    // False for a head that shows nothing, because no question covers it.
    public function areAllAskedAt(string $head): bool
    {
        $shown = $this->shownAt($head) ?? [];

        return [] !== $shown && array_all($shown, fn (string $decision): bool => $this->isAskedAt($head, $decision));
    }

    // The round whose approval asked about the whole head, or null, also when a verdict raised the head's request, because its line names the need that verdict showed.
    public function requestAtTheEndOf(string $head): ?string
    {
        $asked = array_find($this->lines, fn (RecordedEvent $line): bool => LedgerEventKind::OwnerAsked === $line->event->kind
            && $head === $this->headOf($line)
            && !PayloadFields::of($line)->lacks('round')
            && PayloadFields::of($line)->lacks('need'));

        return $asked instanceof RecordedEvent ? PayloadFields::of($asked)->text('round') : null;
    }

    public function answersOn(string $head): OwnerDecisionLines
    {
        return new OwnerDecisionLines(array_values(array_filter($this->lines, fn (RecordedEvent $line): bool => $head === $this->headOf($line))));
    }

    // The heads whose approval of the decision counts for this head: those that show the digest it has here, or had on a head main was merged into. Only while their newest reading still shows it, because an approval covers what the head shows when the owner gives it. Of those the head the question named and every head first read as keeping the decision after it, because the owner answers on whichever the pull request shows then; a head read before the question was approved for itself alone. Where the approval's own line stands does not matter for either, also before the question, because the owner approved the same decision on a head they saw.
    /**
     * @return list<string>
     */
    public function headsWhoseApprovalCarries(string $head, string $decision): array
    {
        $question = $this->questionFor($head, $decision);
        $from = $this->postedAt($head, $decision);
        if (!$question instanceof RecordedEvent || null === $from) {
            return [];
        }

        $named = $this->headOf($question);
        $digests = $this->merges->digestsOf($head, $decision);

        return array_values(array_filter(
            $this->headsEverShowing($decision),
            fn (string $other): bool => [] !== array_intersect($digests, $this->shownAt($other) ?? []) && ($other === $named || $this->firstReadingOf($other, $digests) > $from),
        ));
    }

    // Every other head that ever showed a decision of this one the owner was asked about, every clean merge of main that shows a part of it, every head tied to this one by clean merges of main, and every merge of the same change, because an answer given or withdrawn there changes what this one waits for. Without the heads Intakt never read, because nobody knows what those showed. Null while this head itself is unread after any question, because only its reading shows which heads share a decision with it.
    /**
     * @return ?list<ListedHead>
     */
    public function otherHeadsSharing(ListedHead $listed): ?array
    {
        $shown = $this->shownAt($listed->head);

        if (null === $shown) {
            return array_any($this->lines, static fn (RecordedEvent $line): bool => LedgerEventKind::OwnerAsked === $line->event->kind) ? null : [];
        }

        // By the name, because a send-back or a withdrawal counts under it wherever the question was asked.
        $asked = array_values(array_filter($shown, $this->isAskedByName(...)));

        $others = array_diff(array_unique(array_merge($this->headsKeptSince($listed->head), $this->merges->headsTiedTo($listed->head), $this->merges->headsOfTheSameChangeAs($listed->head), ...array_map($this->headsEverShowing(...), $asked), ...array_map($this->merges->headsWithAPartOf(...), $asked))), [$listed->head]);

        return array_map(static fn (string $head): ListedHead => new ListedHead($listed->project, $listed->change, $head), array_values($others));
    }

    // The heads whose send-back or void ends an older approval of the decision: every head that ever showed it, and every head Intakt never read, because what that one showed is unknown and an older approval must not carry past it.
    /**
     * @return list<string>
     */
    public function headsThatEndApprovals(string $decision): array
    {
        $unread = array_filter($this->lines, fn (RecordedEvent $line): bool => $this->endsApprovals($line) && !$this->readingOf($this->headOf($line)) instanceof RecordedEvent);

        return array_values(array_unique([...$this->headsEverShowing($decision), ...array_map($this->headOf(...), $unread)]));
    }

    // The heads whose send-back or void ends the approval a clean merge of main brought to this head: the head itself, those of the same change, because a merge can show less under another name, and those that end an approval of a decision it shows.
    /**
     * @return list<string>
     */
    public function headsThatEndTheApprovalKeptOn(string $head): array
    {
        return array_values(array_unique([$head, ...$this->merges->headsOfTheSameChangeAs($head), ...array_merge(...array_map($this->headsThatEndApprovals(...), $this->shownAt($head) ?? []))]));
    }

    public function showsAllOf(string $head, string $other): bool
    {
        return $this->merges->showsAllOf($head, $other);
    }

    // Also the clean merges of main that show only a part of the decision, because an approval of the whole must not bring back what the owner rejected on one of those.
    /**
     * @return list<string>
     */
    public function headsThatEndACarriedApproval(string $decision): array
    {
        return array_values(array_unique([...$this->headsThatEndApprovals($decision), ...$this->merges->headsWithAPartOf($decision)]));
    }

    public function isSentBackAfterItsQuestion(string $head, string $decision): bool
    {
        $from = $this->postedAt($head, $decision);
        $heads = $this->headsThatEndACarriedApproval($decision);

        return null !== $from && array_any($this->lines, fn (RecordedEvent $line, int $position): bool => $position > $from && LedgerEventKind::OwnerSentBackHead === $line->event->kind && in_array($this->headOf($line), $heads, true));
    }

    private function isAskedByName(string $decision): bool
    {
        return array_any($this->lines, fn (RecordedEvent $line): bool => null !== $this->askedIn($line) && $this->merges->nameOf($decision) === $this->merges->nameOf($this->askedIn($line)));
    }

    private function questionFor(string $head, string $decision): ?RecordedEvent
    {
        $position = $this->positionOfTheQuestionFor($head, $decision);

        return null === $position ? null : $this->lines[$position];
    }

    private function positionOfTheQuestionFor(string $head, string $decision): ?int
    {
        $digests = $this->merges->digestsOf($head, $decision);

        return array_find_key($this->lines, fn (RecordedEvent $line): bool => in_array($this->askedIn($line), $digests, true));
    }

    // The place of the question's own line, or of the first reading of the head it named when it was posted by an earlier pass whose record failed, because the owner may have answered between that pass and the line. Null while nothing was asked.
    private function postedAt(string $head, string $decision): ?int
    {
        $question = $this->questionFor($head, $decision);

        return $question instanceof RecordedEvent && PayloadFields::of($question)->has('posted_earlier')
            ? $this->firstReadingOf($this->headOf($question), $this->merges->digestsOf($head, $decision))
            : $this->positionOfTheQuestionFor($head, $decision);
    }

    // By the one name of the decision, because a send-back or a withdrawal on any head that shares it ends an approval.
    /**
     * @return list<string>
     */
    private function headsEverShowing(string $decision): array
    {
        $name = $this->merges->nameOf($decision);
        $showing = array_filter($this->lines, fn (RecordedEvent $line): bool => $this->reads($line) && in_array($name, array_map($this->merges->nameOf(...), $this->digestsIn($line)), true));

        return array_values(array_unique(array_map($this->headOf(...), $showing)));
    }

    private function readingOf(string $head): ?RecordedEvent
    {
        return array_last(array_filter($this->lines, fn (RecordedEvent $line): bool => $this->reads($line) && $head === $this->headOf($line)));
    }

    private function reads(RecordedEvent $line): bool
    {
        return LedgerEventKind::OwnerDecisionsShown === $line->event->kind;
    }

    private function endsApprovals(RecordedEvent $line): bool
    {
        return in_array($line->event->kind, [LedgerEventKind::OwnerSentBackHead, LedgerEventKind::OwnerApprovalsVoided], true);
    }

    private function headOf(RecordedEvent $line): string
    {
        return PayloadFields::of($line)->text('head') ?? '';
    }

    /**
     * @param list<string> $digests
     */
    private function firstReadingOf(string $head, array $digests): ?int
    {
        return array_find_key($this->lines, fn (RecordedEvent $line): bool => $this->reads($line) && $head === $this->headOf($line) && [] !== array_intersect($digests, $this->digestsIn($line)));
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
    private function digestsIn(RecordedEvent $line): array
    {
        return array_map(static fn (PayloadFields $entry): string => $entry->text('decision') ?? '', $this->entriesIn($line));
    }

    private function askedIn(RecordedEvent $line): ?string
    {
        return LedgerEventKind::OwnerAsked === $line->event->kind ? PayloadFields::of($line)->text('decision') : null;
    }
}
