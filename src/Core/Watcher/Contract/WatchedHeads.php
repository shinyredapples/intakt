<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Watcher\Domain\CiLine;
use Intakt\Core\Watcher\Domain\DecisionAnswers;
use Intakt\Core\Watcher\Domain\DecisionLines;
use Intakt\Core\Watcher\Domain\OwnerDecisionLines;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;

// Read from the watcher's own lines, because the watch tick writes what CI said of a pull request's head only there.
final readonly class WatchedHeads
{
    // Only these, because they alone tell what CI said (still running, red, or green enough to queue a round), while a failed read or a hand-over says nothing of CI.
    private const array CI_LINES = [LedgerEventKind::HeadPending, LedgerEventKind::HeadRed, LedgerEventKind::RoundQueued];

    public function __construct(
        private Ledger $ledger,
    ) {
    }

    // Only the newest CI line counts, picked by append order, because a pending or queued line written in the red line's second still replaces it. It must come after the round's own start line in append order, because the ledger keeps a line's time to the second, so only that order tells a red line from just before the opening from one just after it in the same second. A round without its start line (the opening writes it in the round's own transaction) cannot be placed, so it keeps its publication's status.
    public function isRedSince(string $project, string $change, string $round): bool
    {
        return $this->redAfter(ChangeMentions::of($project, $change), $round, fn (RecordedEvent $line): bool => $this->counts($line, $project, $change));
    }

    // Only the listed head's CI lines count, because a head listed again is not red for the red CI of the head listed between.
    public function isListedHeadRedSince(ListedHead $listed, string $round): bool
    {
        return $this->redAfter(ChangeMentions::of($listed->project, $listed->change), $round, fn (RecordedEvent $line): bool => $this->counts($line, $listed->project, $listed->change)
            && (LedgerEventKind::ReviewStarted === $line->event->kind || $listed->head === PayloadFields::of($line)->text('head')));
    }

    // Pending while the head's newest CI line says its CI had not finished; red while it says CI failed, or was cancelled with no newer run, which makes a head red too (docs/design/05-architecture/08-merge.md#waiting-for-ci). Null for any other line: a wait for the head's commit or a head that did not boot is no CI result. No line says that CI turned green, so a caller asks OwedReads too.
    public function newestCiOn(ListedHead $listed): ?NewestCi
    {
        return CiLine::says($this->newestCiLineOn($listed));
    }

    // Null while the owner decided nothing here, because this reads one head alone; an approval of the same owner decision on another head counts only for the ask, in protectedAskStateAt().
    public function ownerDecisionOn(ListedHead $listed): ?OwnerHeadDecision
    {
        return $this->ownerLinesOf($listed)->standing();
    }

    // The moment up to which the forge voided every approval of the head, or null, because the watcher must not record an approval that an older read of the forge still carries.
    public function ownerApprovalsVoidedUntil(ListedHead $listed): ?DateTimeImmutable
    {
        return $this->ownerLinesOf($listed)->approvalsVoidedUntil();
    }

    // The round whose owner findings are open at this head, or null. The newest publication line of the head decides, so a later round, or a withdrawal, of the same head replaces the one before. The owner's standing approval of the head settles every round of it, also one published later, because no review voids it; a send-back, or an approval the forge voided, leaves the findings open. An older release's approval names its round, and settles only that one, after its publication line in append order.
    public function ownerFindingsOpenAt(string $project, string $change, string $head): ?string
    {
        $lines = $this->ownerLinesOf(new ListedHead($project, $change, $head), LedgerEventKind::OwnerFindingsPublished);

        if (OwnerDecisionKind::Approval === $lines->standing()?->kind) {
            return null;
        }

        return array_reduce($lines->counting(), fn (?string $open, RecordedEvent $line): ?string => $this->awaitedAfter($line, $open));
    }

    // Null when no ask covers this head, because a pending status alone proves none: neither a request naming it nor a question about each decision it shows.
    public function protectedAskAt(string $project, string $change, string $head): ?ProtectedAsk
    {
        $lines = $this->decisionLinesOf($project, $change);

        return $this->isAskedAbout($lines, $head)
            ? new ProtectedAsk($lines->answersOn($head)->ask()->round ?? $this->requestKeptAt($lines, $head), $this->askStateIn($lines, $head) ?? ProtectedAskState::Open)
            : null;
    }

    // Null while the owner was not asked about this head and no answer decides it, because an approval given before the request answers it as well as one given after. Open only together with protectedAskAt(), because a head with one decision asked and another not is still to be asked about.
    public function protectedAskStateAt(string $project, string $change, string $head): ?ProtectedAskState
    {
        $lines = $this->decisionLinesOf($project, $change);
        $state = $this->askStateIn($lines, $head);

        return ProtectedAskState::Open === $state && !$this->isAskedAbout($lines, $head) ? null : $state;
    }

    // Whether the owner answered a question about a decision of the head by sending back another head that showed it, and nothing newer, because that answer covers no later head and the question alone would leave this one waiting for good.
    public function isSentBackSinceTheQuestion(ListedHead $listed): bool
    {
        return new DecisionAnswers($this->decisionLinesOf($listed->project, $listed->change))->isSentBackSinceTheQuestion($listed->head);
    }

    // Read beside the listed head, because the owner may still answer on these, or take an answer back there, and it then counts for this one too. Null while nobody can tell which they are, and told by the same ledger read as the list, because another pass may record the missing reading between two.
    /**
     * @return ?list<ListedHead>
     */
    public function otherHeadsSharingItsDecisions(ListedHead $listed): ?array
    {
        return $this->decisionLinesOf($listed->project, $listed->change)->otherHeadsSharing($listed);
    }

    // Whether the owner approved the dependency change the head shows, there or on another head that shows the same one. What the owner said on the head itself comes first, because that is about the whole head. The head's other decisions are left out of an approval from another head, because one still open there says nothing about this one. As the ledger holds it, so a caller that acts on it asks OwnerAnswers instead.
    public function isDependencyChangeApproved(ListedHead $listed): bool
    {
        $lines = $this->decisionLinesOf($listed->project, $listed->change);
        $own = $lines->answersOn($listed->head);

        if ($own->askState() instanceof ProtectedAskState) {
            return OwnerDecisionKind::Approval === $own->standing()?->kind && ProtectedAskState::Approved === $this->askStateIn($lines, $listed->head);
        }

        $dependencies = $lines->dependencyDecisionsAt($listed->head) ?? [];

        // On the merged head's own approval too, because a clean merge of main keeps it also when no question was asked about the change.
        return new DecisionAnswers($lines)->areApproved($dependencies) || ([] !== $dependencies && ProtectedAskState::Approved === $this->stateKeptAt($lines, $listed->head));
    }

    // Because a settled head needs no further look: it was read, and it is a dependency bot's, the owner decided it, every decision it shows has its question or the request at the end, or it is a clean merge of main into a head whose approval or request it keeps.
    public function areOwnerDecisionsSettledAt(ListedHead $listed): bool
    {
        $lines = $this->decisionLinesOf($listed->project, $listed->change);
        $shown = $lines->shownAt($listed->head);

        return null !== $shown && (
            [] === $shown
            || $lines->areAllAsked($shown)
            || $lines->isByDependencyBot($listed->head)
            || $lines->involvesOwner($listed->head)
            || $this->stateKeptAt($lines, $listed->head) instanceof ProtectedAskState
        );
    }

    // Whether the head needs no question of its own, because the owner decided on it or already has the request at the end about the whole head.
    public function isOwnerInvolvedAt(ListedHead $listed): bool
    {
        return $this->decisionLinesOf($listed->project, $listed->change)->involvesOwner($listed->head);
    }

    // Whether a verdict that shows a need may still raise its request, because the owner is asked about a head once and a dependency bot's only at the end. False for a head that was never read, because no question then stands in the way of the request at the end.
    public function mayAVerdictAskAt(ListedHead $listed): bool
    {
        return $this->decisionLinesOf($listed->project, $listed->change)->mayAVerdictAskAt($listed->head);
    }

    // What the first reading of the head recorded of each decision, or null while it was never read, because a later pass must not repeat that reading.
    /**
     * @return ?list<PayloadFields>
     */
    public function ownerDecisionsReadAt(ListedHead $listed): ?array
    {
        return $this->decisionLinesOf($listed->project, $listed->change)->readAt($listed->head);
    }

    public function isOwnerDecisionAsked(ListedHead $listed, string $decision): bool
    {
        return $this->decisionLinesOf($listed->project, $listed->change)->isAsked($decision);
    }

    // False for a head that was never read, because what it changes is then unknown.
    public function showsNoDependencyDecision(ListedHead $listed): bool
    {
        return [] === $this->decisionLinesOf($listed->project, $listed->change)->dependencyDecisionsAt($listed->head);
    }

    // Always with every kind that says what the owner decided, because a reader that left one out would keep an approval the forge voided. Found by the head and in append order, because only few lines name one head; the ask is found by the pull request's address, in both spellings.
    private function ownerLinesOf(ListedHead $listed, LedgerEventKind ...$others): OwnerDecisionLines
    {
        $lines = $this->ledger->readOfKindsMentioning(new Mentions($listed->head), LedgerEventKind::OwnerApprovedHead, LedgerEventKind::OwnerSentBackHead, LedgerEventKind::OwnerApprovalsVoided, ...array_values($others));

        return new OwnerDecisionLines(array_values(array_filter([...$lines], fn (RecordedEvent $line): bool => $this->names($line, $listed->project, $listed->change) && $listed->head === PayloadFields::of($line)->text('head'))));
    }

    // All the owner's lines of the pull request in one read, because a decision's answer can stand on any of its heads.
    private function decisionLinesOf(string $project, string $change): DecisionLines
    {
        $lines = $this->ledger->readOfKindsMentioning(
            ChangeMentions::of($project, $change),
            LedgerEventKind::OwnerDecisionsShown,
            LedgerEventKind::OwnerAsked,
            LedgerEventKind::OwnerApprovedHead,
            LedgerEventKind::OwnerSentBackHead,
            LedgerEventKind::OwnerApprovalsVoided,
        );

        return new DecisionLines(array_values(array_filter([...$lines], fn (RecordedEvent $line): bool => $this->names($line, $project, $change))));
    }

    private function isAskedAbout(DecisionLines $lines, string $head): bool
    {
        return $lines->answersOn($head)->ask() instanceof ProtectedAsk
            || $lines->areAllAsked($lines->shownAt($head) ?? [])
            || ProtectedAskState::Open === $this->stateKeptAt($lines, $head);
    }

    // The head's own answer first, but an approval only while no newer send-back or void ended it on a decision the head shows, because the branch can move back to a head approved before it. Then what a clean merge of main keeps, because the owner approved the merged head as a whole and a question about one of its decisions alone would leave this one waiting.
    private function askStateIn(DecisionLines $lines, string $head): ?ProtectedAskState
    {
        $own = $lines->answersOn($head);
        $answers = new DecisionAnswers($lines);
        $state = $own->askState();

        if (ProtectedAskState::Approved === $state) {
            return $answers->endApprovalOf($head, $own->standing()) ? ProtectedAskState::Open : $state;
        }

        $kept = $state instanceof ProtectedAskState ? null : $this->stateKeptAt($lines, $head);

        return $state ?? (ProtectedAskState::Approved === $kept ? $kept : $answers->carriedTo($head) ?? $kept);
    }

    // What a clean merge of main keeps of the head it was made on: the owner's approval, or the request that still waits for an answer. Null for any other head and after a send-back, because that answer settles the request and carries to no later head.
    private function stateKeptAt(DecisionLines $lines, string $head): ?ProtectedAskState
    {
        $merged = $lines->headKeptBy($head);
        $state = null === $merged ? null : $this->askStateIn($lines, $merged);

        return match (true) {
            null === $merged, ProtectedAskState::SentBack === $state => null,
            ProtectedAskState::Approved === $state => $state,
            // Not for a request a verdict raised, because a reviewer's class belongs to the head it judged and this one gets its own.
            default => null !== $lines->requestAtTheEndOf($merged) || $lines->areAllAsked($lines->shownAt($merged) ?? []) || $this->stateKeptAt($lines, $merged) instanceof ProtectedAskState ? ProtectedAskState::Open : null,
        };
    }

    // The round of the request at the end that still waits on a head before this one, because the owner answers it for this head as well.
    private function requestKeptAt(DecisionLines $lines, string $head): ?string
    {
        $merged = ProtectedAskState::Open === $this->stateKeptAt($lines, $head) ? $lines->headKeptBy($head) : null;

        return null === $merged ? null : $lines->requestAtTheEndOf($merged) ?? $this->requestKeptAt($lines, $merged);
    }

    private function newestCiLineOn(ListedHead $listed): ?RecordedEvent
    {
        $newest = null;

        foreach ($this->ledger->readOfKindsMentioning(ChangeMentions::of($listed->project, $listed->change), ...self::CI_LINES) as $line) {
            if ($this->names($line, $listed->project, $listed->change) && $listed->head === PayloadFields::of($line)->text('head')) {
                $newest = $line;
            }
        }

        return $newest;
    }

    // A failed boot is left out before the newest line is taken, because a red line with a cause is a head that failed to boot: no CI result, so it neither is red CI nor replaces the red CI before it.
    private function counts(RecordedEvent $line, string $project, string $change): bool
    {
        return $this->names($line, $project, $change) && !$this->isFailedBoot($line);
    }

    private function names(RecordedEvent $line, string $project, string $change): bool
    {
        $payload = PayloadFields::of($line);
        $named = $payload->text('change');

        return $project === $payload->text('project') && null !== $named && ChangeAddress::sameChange($named, $change);
    }

    private function isFailedBoot(RecordedEvent $line): bool
    {
        return LedgerEventKind::HeadRed === $line->event->kind && !PayloadFields::of($line)->lacks('cause');
    }

    /**
     * @param Closure(RecordedEvent): bool $counts
     */
    private function redAfter(Mentions $mentions, string $round, Closure $counts): bool
    {
        $opened = false;
        $red = false;

        foreach ($this->ledger->readOfKindsMentioning($mentions, LedgerEventKind::ReviewStarted, ...self::CI_LINES) as $line) {
            if (!$counts($line)) {
                continue;
            }

            if (LedgerEventKind::ReviewStarted === $line->event->kind) {
                $opened = $opened || $round === PayloadFields::of($line)->text('round');

                continue;
            }

            $red = $opened && LedgerEventKind::HeadRed === $line->event->kind;
        }

        return $red;
    }

    private function awaitedAfter(RecordedEvent $line, ?string $open): ?string
    {
        $payload = PayloadFields::of($line);
        $round = $payload->text('round');

        return match ($line->event->kind) {
            LedgerEventKind::OwnerFindingsPublished => 'open' === $payload->text('findings') ? $round : null,
            LedgerEventKind::OwnerApprovedHead => $round === $open ? null : $open,
            default => $open,
        };
    }
}
