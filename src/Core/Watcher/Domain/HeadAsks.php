<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Watcher\Contract\ProtectedAsk;
use Intakt\Core\Watcher\Contract\ProtectedAskState;

// Whether the owner was asked about a head and where that request stands, from its own lines, the answers its decisions carry and what a clean merge of main keeps, because each of them alone would ask the owner twice.
final readonly class HeadAsks
{
    private DecisionAnswers $answers;

    public function __construct(
        private DecisionLines $lines,
    ) {
        $this->answers = new DecisionAnswers($lines);
    }

    // Null when no ask covers this head.
    public function askOn(string $head): ?ProtectedAsk
    {
        return $this->isAskedAbout($head)
            ? new ProtectedAsk($this->lines->answersOn($head)->ask()->round ?? $this->requestKeptAt($head), $this->stateAt($head) ?? ProtectedAskState::Open)
            : null;
    }

    public function isAskedAbout(string $head): bool
    {
        return $this->lines->answersOn($head)->ask() instanceof ProtectedAsk
            || $this->lines->areAllAsked($this->lines->shownAt($head) ?? [])
            || ProtectedAskState::Open === $this->stateKeptAt($head);
    }

    // The head's own answer first, but an approval only while no newer send-back or void ended it on a decision the head shows, because the branch can move back to a head approved before it. Then what a clean merge of main keeps, because the owner approved the merged head as a whole and a question about one of its decisions alone would leave this one waiting.
    public function stateAt(string $head): ?ProtectedAskState
    {
        $own = $this->lines->answersOn($head);
        $state = $own->askState();

        if (ProtectedAskState::Approved === $state) {
            return $this->answers->endApprovalOf($head, $own->standing()) ? ProtectedAskState::Open : $state;
        }

        $kept = $state instanceof ProtectedAskState ? null : $this->stateKeptAt($head);

        return $state ?? (ProtectedAskState::Approved === $kept ? $kept : $this->answers->carriedTo($head) ?? $kept);
    }

    // What a clean merge of main keeps of the head it was made on: the owner's approval, or the request that still waits for an answer. Null for any other head and after a send-back, because that answer settles the request and carries to no later head.
    public function stateKeptAt(string $head): ?ProtectedAskState
    {
        $merged = $this->lines->headKeptBy($head);
        $state = null === $merged ? null : $this->stateAt($merged);

        return match (true) {
            null === $merged, ProtectedAskState::SentBack === $state => null,
            ProtectedAskState::Approved === $state => $state,
            // Not for a request a verdict raised, because a reviewer's class belongs to the head it judged and this one gets its own.
            default => $this->isAskedAboutAsAWhole($merged) ? ProtectedAskState::Open : null,
        };
    }

    // The round of the request at the end that still waits on a head before this one, because the owner answers it for this head as well.
    private function requestKeptAt(string $head): ?string
    {
        $merged = ProtectedAskState::Open === $this->stateKeptAt($head) ? $this->lines->headKeptBy($head) : null;

        return null === $merged ? null : $this->lines->requestAtTheEndOf($merged) ?? $this->requestKeptAt($merged);
    }

    private function isAskedAboutAsAWhole(string $head): bool
    {
        return null !== $this->lines->requestAtTheEndOf($head)
            || $this->lines->areAllAsked($this->lines->shownAt($head) ?? [])
            || $this->stateKeptAt($head) instanceof ProtectedAskState;
    }
}
