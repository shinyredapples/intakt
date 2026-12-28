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

    // On any head that keeps a decision of this one, also one read before the question, because a send-back needs no question to count. False for an older release's approval, because it names no time to compare.
    public function sendBackSince(string $head, ?OwnerHeadDecision $approval): bool
    {
        $keeping = array_merge(...array_map($this->decisions->headsKeeping(...), $this->decisions->shownAt($head) ?? []));

        return $approval instanceof OwnerHeadDecision && array_any($this->standingOnEach($keeping), static fn (OwnerHeadDecision $standing): bool => OwnerDecisionKind::Changes === $standing->kind && $standing->overrides($approval));
    }

    private function isApproved(string $decision): bool
    {
        $newest = array_reduce(
            $this->standingOnEach($this->decisions->answeringHeadsOf($decision)),
            static fn (?OwnerHeadDecision $newest, OwnerHeadDecision $standing): OwnerHeadDecision => !$newest instanceof OwnerHeadDecision || $standing->overrides($newest) ? $standing : $newest,
        );

        return OwnerDecisionKind::Approval === $newest?->kind;
    }

    /**
     * @param list<string> $heads
     *
     * @return list<OwnerHeadDecision>
     */
    private function standingOnEach(array $heads): array
    {
        return array_values(array_filter(array_map($this->standingOn, $heads)));
    }
}
