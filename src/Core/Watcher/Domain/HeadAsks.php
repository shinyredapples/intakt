<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Watcher\Contract\ProtectedAsk;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;

// Whether the owner was asked about a head and where that request stands, from its own lines, the answers its decisions carry and what a clean merge of main keeps, because each of them alone would ask the owner twice.
final readonly class HeadAsks
{
    private DecisionAnswers $answers;

    public function __construct(
        private DecisionLines $lines,
    ) {
        $this->answers = new DecisionAnswers($lines);
    }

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
        $answer = $this->answerWith($head, $this->keptOn($head));
        $own = $this->lines->answersOn($head);

        return true === $answer?->isApproval() && ProtectedAskState::Approved === $own->askState() && $this->answers->endApprovalOfTheListed($head, $own->standing()) ? ProtectedAskState::Open : $answer?->state;
    }

    // What a clean merge of main keeps of the head it was made on: the owner's approval, or the request that still waits for an answer. Null for any other head, after a send-back, because that answer settles the request and carries to no later head, and once a newer answer ended the approval, because this head then needs a request of its own.
    public function stateKeptAt(string $head): ?ProtectedAskState
    {
        return $this->keptOn($head)?->state;
    }

    private function keptOn(string $head): ?HeadAnswer
    {
        return array_last($this->keptAlongTheMergesTo($head));
    }

    // The round of the request at the end that still waits on a head before this one, because the owner answers it for this head as well.
    private function requestKeptAt(string $head): ?string
    {
        foreach (array_reverse($this->keptAlongTheMergesTo($head), preserve_keys: true) as $merged => $kept) {
            $isOpen = ProtectedAskState::Open === $kept?->state;
            $request = $isOpen ? $this->lines->requestAtTheEndOf($merged) : null;

            if (!$isOpen || null !== $request) {
                return $request;
            }
        }

        return null;
    }

    // What each clean merge in the row up to the head kept, by the head it was made on and the oldest first. One pass from the oldest, because each answer builds on the one before it, and asking back from the newest would read the older heads twice for every merge.
    /**
     * @return array<string, ?HeadAnswer>
     */
    private function keptAlongTheMergesTo(string $head): array
    {
        $answers = [];
        $kept = null;
        $row = array_reverse([$head, ...$this->lines->headsKeptSince($head)]);

        foreach (array_slice($row, 0, -1) as $position => $merged) {
            $kept = $answers[$merged] = $this->unlessEndedOn($row[$position + 1], $this->keptOf($merged, $kept));
        }

        return $answers;
    }

    private function keptOf(string $merged, ?HeadAnswer $keptThere): ?HeadAnswer
    {
        $answer = $this->answerWith($merged, $keptThere);

        return match (true) {
            ProtectedAskState::SentBack === $answer?->state, $this->isApprovalSentBackSince($merged, $answer) => null,
            true === $answer?->isApproval() => $answer,
            // Not for a request a verdict raised, because a reviewer's class belongs to the head it judged and this one gets its own.
            default => $keptThere instanceof HeadAnswer || $this->isAskedAboutAsAWhole($merged) ? new HeadAnswer(ProtectedAskState::Open) : null,
        };
    }

    // Asked of every merge in the row, because the owner can take the approval back on any of them.
    private function unlessEndedOn(string $head, ?HeadAnswer $kept): ?HeadAnswer
    {
        return $kept instanceof HeadAnswer && $kept->isApproval() && $this->answers->endKeptApprovalOn($head, $kept->approval) ? null : $kept;
    }

    private function answerWith(string $head, ?HeadAnswer $kept): ?HeadAnswer
    {
        $own = $this->lines->answersOn($head);
        $state = $own->askState();

        if (ProtectedAskState::Approved === $state) {
            return $this->answers->endApprovalOf($head, $own->standing()) ? new HeadAnswer(ProtectedAskState::Open) : new HeadAnswer($state, $own->standing());
        }

        if ($state instanceof ProtectedAskState) {
            return new HeadAnswer($state);
        }

        return true === $kept?->isApproval() ? $kept : $this->answers->carriedTo($head) ?? $kept;
    }

    // Because the request the head's own approval answered is settled for good once the owner sends the same change back elsewhere, and nobody would answer it again.
    private function isApprovalSentBackSince(string $head, ?HeadAnswer $answer): bool
    {
        return true !== $answer?->isApproval() && OwnerDecisionKind::Approval === $this->lines->answersOn($head)->standing()?->kind && $this->answers->isSentBack($head);
    }

    // Not by questions a send-back answered since, because a later merge that shows less would then wait behind them and get no question of its own.
    private function isAskedAboutAsAWhole(string $head): bool
    {
        return null !== $this->lines->requestAtTheEndOf($head) || ($this->lines->areAllAsked($this->lines->shownAt($head) ?? []) && !$this->answers->isSentBackSinceTheQuestion($head));
    }
}
