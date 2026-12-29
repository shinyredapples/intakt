<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Closure;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;

// What the owner's answers on the other heads of a pull request say of one head, because heads that show the same decision share its answer.
final readonly class DecisionAnswers
{
    /**
     * @param Closure(string): ?OwnerHeadDecision $standingOn
     */
    public function __construct(
        private DecisionLines $decisions,
        private Closure $standingOn,
    ) {
    }

    // Null for a head that shows no decision Intakt asked about. Approved only while the newest answer on every one of them is an approval; a send-back carries nowhere, so the head then waits.
    public function carriedTo(string $head): ?ProtectedAskState
    {
        $shown = $this->decisions->shownAt($head) ?? [];

        if (!array_any($shown, $this->decisions->isAsked(...))) {
            return null;
        }

        return array_all($shown, $this->isApproved(...)) ? ProtectedAskState::Approved : ProtectedAskState::Open;
    }

    // Whether a send-back newer than the head's own approval is the newest answer on a decision it shows, because a still newer approval elsewhere lifts that send-back here as it does on a fresh head. False for an older release's approval, because it names no time to compare.
    public function sendBackSince(string $head, ?OwnerHeadDecision $approval): bool
    {
        return $approval instanceof OwnerHeadDecision && array_any($this->decisions->shownAt($head) ?? [], function (string $decision) use ($approval): bool {
            $newest = $this->newestOn($decision);

            return OwnerDecisionKind::Changes === $newest?->kind && $newest->overrides($approval);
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
        $answers = array_filter(array_map(fn (string $head): ?OwnerHeadDecision => $this->countingOn($head, $approvable), $this->decisions->headsWhoseSendBackCounts($decision)));

        return array_reduce($answers, static fn (?OwnerHeadDecision $newest, OwnerHeadDecision $answer): OwnerHeadDecision => !$newest instanceof OwnerHeadDecision || $answer->overrides($newest) ? $answer : $newest);
    }

    // A send-back from every head that keeps the decision or may keep it, because it needs no question to count; an approval only from the heads whose approval carries.
    /**
     * @param list<string> $approvable
     */
    private function countingOn(string $head, array $approvable): ?OwnerHeadDecision
    {
        $standing = ($this->standingOn)($head);

        return OwnerDecisionKind::Changes === $standing?->kind || in_array($head, $approvable, true) ? $standing : null;
    }
}
