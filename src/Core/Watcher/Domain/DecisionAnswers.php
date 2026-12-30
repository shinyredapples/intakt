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
    public function carriedTo(string $head): ?ProtectedAskState
    {
        $shown = $this->decisions->shownAt($head) ?? [];

        if (!array_any($shown, $this->decisions->isAsked(...))) {
            return null;
        }

        return $this->areApproved($shown) ? ProtectedAskState::Approved : ProtectedAskState::Open;
    }

    // False for no decision at all, because no answer covers a head nobody read.
    /**
     * @param list<string> $decisions
     */
    public function areApproved(array $decisions): bool
    {
        return [] !== $decisions && array_all($decisions, $this->isApproved(...));
    }

    // Whether the head's own approval no longer counts for a decision it shows, as it would not on a fresh head: a newer send-back is the newest answer on the decision, or a void covers the approval, and no still newer approval elsewhere lifts either. False for an older release's approval, because it names no time to compare.
    public function endApprovalOf(string $head, ?OwnerHeadDecision $approval): bool
    {
        return $approval instanceof OwnerHeadDecision && array_any($this->decisions->shownAt($head) ?? [], function (string $decision) use ($approval): bool {
            $newest = $this->newestOn($decision);

            return OwnerDecisionKind::Approval !== $newest?->kind && (true === $newest?->overrides($approval) || $approval->isVoidedBy($this->voidedUntil($decision)));
        });
    }

    public function isSentBackSinceTheQuestion(string $head): bool
    {
        return array_any($this->decisions->shownAt($head) ?? [], fn (string $decision): bool => OwnerDecisionKind::Changes === $this->newestOn($decision)?->kind && $this->decisions->isSentBackAfterItsQuestion($decision));
    }

    private function isApproved(string $decision): bool
    {
        return OwnerDecisionKind::Approval === $this->newestOn($decision)?->kind;
    }

    private function newestOn(string $decision): ?OwnerHeadDecision
    {
        $approvable = $this->decisions->headsWhoseApprovalCarries($decision);
        $until = $this->voidedUntil($decision);
        $answers = array_filter(array_map(fn (string $head): ?OwnerHeadDecision => $this->countingOn($head, $approvable, $until), $this->decisions->headsThatEndApprovals($decision)));

        return array_reduce($answers, static fn (?OwnerHeadDecision $newest, OwnerHeadDecision $answer): OwnerHeadDecision => !$newest instanceof OwnerHeadDecision || $answer->overrides($newest) ? $answer : $newest);
    }

    // The latest void on any head that shares the decision, because the dismissed review may have been the send-back that replaced an approval given on another of them. A void is no answer itself, because a send-back is asked about again and a withdrawn approval is not.
    private function voidedUntil(string $decision): ?DateTimeImmutable
    {
        $moments = array_filter(array_map(fn (string $head): ?DateTimeImmutable => $this->decisions->answersOn($head)->approvalsVoidedUntil(), $this->decisions->headsThatEndApprovals($decision)));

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
