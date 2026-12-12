<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\OpenChange;

final readonly class SettleHeads
{
    public function __construct(
        private SettleHead $settle,
        private RoundStarts $starts,
        private HeadBackOff $backOff,
    ) {
    }

    /**
     * @param list<HeadDecision> $decisions
     */
    public function offerEach(WatchedProject $project, array $decisions): void
    {
        foreach ($decisions as $decision) {
            if ($decision->startsRound()) {
                $this->starts->offer($project, $decision);
            }
        }
    }

    // Each head on its own, because one head that cannot be settled must not hold back the others or the ledger lines owed.
    /**
     * @param list<HeadDecision>       $decisions
     * @param list<AdmittedReviewHead> $admitted
     */
    public function settleEach(WatchedProject $project, array $decisions, array $admitted): void
    {
        foreach ($decisions as $decision) {
            $admission = $this->admissionOf($project, $decision, $admitted);
            $this->backOff->tryAlone($project->name, $decision->change, fn () => $this->settle->settle($project, $decision, $admission));
        }

        $this->starts->recordQueued($project->name);
    }

    // The work a head owes that no CI read decides, each head on its own like settleEach(), because a handed-over head gets no CI read, yet an approval already on the forge must still be withdrawn.
    /**
     * @param list<OpenChange> $heads
     */
    public function retryOwedOf(WatchedProject $project, array $heads): void
    {
        foreach ($heads as $head) {
            $this->backOff->tryAlone($project->name, $head, fn () => $this->settle->retryOwed($project, $head));
        }
    }

    // Matched by project, change and commit, so an admission of another head of the change never starts this one; and only on finished CI, because the lane may admit by age on its own pending read.
    /**
     * @param list<AdmittedReviewHead> $admitted
     */
    private function admissionOf(WatchedProject $project, HeadDecision $decision, array $admitted): ?AdmittedReviewHead
    {
        return array_find(
            $admitted,
            static fn (AdmittedReviewHead $head): bool => $head->project() === $project->name
                && $head->change()->value === $decision->change->id->value
                && $head->commit()->equals($decision->change->head)
                && $head->admittedOnFinishedCi(),
        );
    }
}
