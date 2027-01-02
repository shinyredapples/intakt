<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use DateTimeImmutable;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;

// What the owner's answers on the other heads of a pull request say of one head, because heads that show the same decision share its answer.
final readonly class DecisionAnswers
{
    public function __construct(
        private DecisionLines $decisions,
    ) {
    }

    // Null for a head that shows no decision Intakt asked about. Approved only while the newest answer on every one of them is an approval; a send-back carries nowhere, so the head then waits.
    public function carriedTo(string $head): ?HeadAnswer
    {
        $shown = $this->decisions->shownAt($head) ?? [];

        if (!array_any($shown, fn (string $decision): bool => $this->decisions->isAskedAt($head, $decision))) {
            return null;
        }

        return $this->areApprovedAt($head, $shown) ? new HeadAnswer(ProtectedAskState::Approved, $this->oldestApprovalOf($head, $shown)) : new HeadAnswer(ProtectedAskState::Open);
    }

    // False for no decision at all, because no answer covers a head nobody read.
    /**
     * @param list<string> $decisions
     */
    public function areApprovedAt(string $head, array $decisions): bool
    {
        return [] !== $decisions && array_all($decisions, fn (string $decision): bool => OwnerDecisionKind::Approval === $this->newestCarriedOn($head, $decision)?->kind);
    }

    // Whether the head's own approval no longer counts for a decision it shows, as it would not on a fresh head: a newer send-back is the newest answer on the decision, or a void covers the approval, and no still newer approval elsewhere lifts either. False for an older release's approval, because it names no time to compare.
    public function endApprovalOf(string $head, ?OwnerHeadDecision $approval): bool
    {
        return $this->areEnding($head, $approval, array_map($this->decisions->headsThatEndApprovals(...), $this->decisionsOf($head)));
    }

    // The same for the head the pull request shows, also by an answer on a clean merge that shows only a part of a decision, because the branch can move back to this head and would bring back what the owner rejected there. Not asked while a later merge looks at what this head had, because that merge can show another part and compares for itself.
    public function endApprovalOfTheListed(string $head, ?OwnerHeadDecision $approval): bool
    {
        return $this->areEnding($head, $approval, array_map($this->decisions->headsThatEndACarriedApproval(...), $this->decisionsOf($head)));
    }

    // Whether the owner's newer word ends the approval a clean merge of main brought to this head: a void that covers it, or a newer send-back that still stands, on any head that shows a part of the same change. A later approval lifts a send-back only from a head that shows all this one does, because the owner then approved no less than what waits here. An approval without its time is ended by either, because nothing shows that it is the newer one.
    public function endKeptApprovalOn(string $head, ?OwnerHeadDecision $approval): bool
    {
        $ending = $this->decisions->headsThatEndTheApprovalKeptOn($head);
        $until = $this->voidedUntil($ending);

        if ($until instanceof DateTimeImmutable && (!$approval instanceof OwnerHeadDecision || $approval->isVoidedBy($until))) {
            return true;
        }

        $standing = array_map(function (string $other) use ($head, $until): ?OwnerHeadDecision {
            $lines = $this->decisions->answersOn($other);

            return $this->decisions->showsAllOf($other, $head) ? $lines->standing($until) : $lines->newestSendBack();
        }, $ending);

        return array_any($standing, static fn (?OwnerHeadDecision $answer): bool => OwnerDecisionKind::Changes === $answer?->kind && (!$approval instanceof OwnerHeadDecision || $answer->overrides($approval)));
    }

    // Whether the newest answer on a decision the head shows is a send-back, because that one settles the head's request and a later head needs its own.
    public function isSentBack(string $head): bool
    {
        return array_any($this->decisions->shownAt($head) ?? [], fn (string $decision): bool => OwnerDecisionKind::Changes === $this->newestOn($head, $decision)?->kind);
    }

    public function isSentBackSinceTheQuestion(string $head): bool
    {
        return array_any($this->decisions->shownAt($head) ?? [], fn (string $decision): bool => OwnerDecisionKind::Changes === $this->newestCarriedOn($head, $decision)?->kind && $this->decisions->isSentBackAfterItsQuestion($head, $decision));
    }

    // By the decision, so each one's heads stay beside it.
    /**
     * @return array<string, string>
     */
    private function decisionsOf(string $head): array
    {
        $shown = $this->decisions->shownAt($head) ?? [];

        return array_combine($shown, $shown);
    }

    /**
     * @param array<string, list<string>> $endingByDecision
     */
    private function areEnding(string $head, ?OwnerHeadDecision $approval, array $endingByDecision): bool
    {
        return $approval instanceof OwnerHeadDecision && array_any($endingByDecision, function (array $ending, string $decision) use ($head, $approval): bool {
            $newest = $this->newestAmong($head, $decision, $ending);

            return OwnerDecisionKind::Approval !== $newest?->kind && (true === $newest?->overrides($approval) || $approval->isVoidedBy($this->voidedUntil($ending)));
        });
    }

    // For a head without an answer of its own, because there a rejected part of the decision must hold all of it.
    private function newestCarriedOn(string $head, string $decision): ?OwnerHeadDecision
    {
        return $this->newestAmong($head, $decision, $this->decisions->headsThatEndACarriedApproval($decision));
    }

    // The oldest of the decisions' own approvals, because the head is approved only while each of them still is.
    /**
     * @param list<string> $decisions
     */
    private function oldestApprovalOf(string $head, array $decisions): ?OwnerHeadDecision
    {
        $approvals = array_filter(array_map(fn (string $decision): ?OwnerHeadDecision => $this->newestCarriedOn($head, $decision), $decisions));
        usort($approvals, static fn (OwnerHeadDecision $one, OwnerHeadDecision $other): int => $one->decidedAt <=> $other->decidedAt);

        return array_first($approvals);
    }

    private function newestOn(string $head, string $decision): ?OwnerHeadDecision
    {
        return $this->newestAmong($head, $decision, $this->decisions->headsThatEndApprovals($decision));
    }

    /**
     * @param list<string> $ending
     */
    private function newestAmong(string $head, string $decision, array $ending): ?OwnerHeadDecision
    {
        $approvable = $this->decisions->headsWhoseApprovalCarries($head, $decision);
        $until = $this->voidedUntil($ending);
        $answers = array_filter(array_map(fn (string $other): ?OwnerHeadDecision => $this->countingOn($other, $approvable, $until), $ending));

        return array_reduce($answers, static fn (?OwnerHeadDecision $newest, OwnerHeadDecision $answer): OwnerHeadDecision => !$newest instanceof OwnerHeadDecision || $answer->overrides($newest) ? $answer : $newest);
    }

    // The latest void on any of the heads that share the decision, because the dismissed review may have been the send-back that replaced an approval given on another of them. A void is no answer itself, because a send-back is asked about again and a withdrawn approval is not.
    /**
     * @param list<string> $ending
     */
    private function voidedUntil(array $ending): ?DateTimeImmutable
    {
        $moments = array_filter(array_map(fn (string $head): ?DateTimeImmutable => $this->decisions->answersOn($head)->approvalsVoidedUntil(), $ending));

        return [] === $moments ? null : max($moments);
    }

    // An approval only from the heads whose approval carries. From every other head that showed the decision or may have shown it the newest send-back, also under a later approval of that head, because that approval counts for the head alone and the send-back had ended the older ones.
    /**
     * @param list<string> $approvable
     */
    private function countingOn(string $head, array $approvable, ?DateTimeImmutable $until): ?OwnerHeadDecision
    {
        $answers = $this->decisions->answersOn($head);

        return in_array($head, $approvable, true) ? $answers->standing($until) : $answers->newestSendBack();
    }
}
