<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Watcher\Domain\HeadDecision;

final readonly class SettleHeads
{
    public function __construct(
        private SettleHead $settle,
        private RoundStarts $starts,
        private HeadBackOff $backOff,
    ) {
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

    // Matched by project, change and commit, so an admission of an older or newer head of the same change never starts the decided one; and only one given on finished CI, because a head the lane admits by age on its own pending read is not the head this tick read green.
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
