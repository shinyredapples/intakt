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

    // Each head on its own, because one head that cannot be settled must not hold back the others or the ledger lines owed; the admitted heads first, in the lane's order, so finished CI starts its round before a head admitted by age.
    /**
     * @param list<HeadDecision>         $decisions
     * @param list<AdmittedReviewHead> $admitted
     */
    public function settleEach(WatchedProject $project, array $decisions, array $admitted): void
    {
        foreach ($this->inLaneOrder($project, $decisions, $admitted) as [$decision, $admission]) {
            $this->backOff->tryAlone($project->name, $decision->change, fn () => $this->settle->settle($project, $decision, $admission));
        }

        $this->starts->recordQueued($project->name);
    }

    /**
     * @param list<HeadDecision>         $decisions
     * @param list<AdmittedReviewHead> $admitted
     *
     * @return list<array{HeadDecision, ?AdmittedReviewHead}>
     */
    private function inLaneOrder(WatchedProject $project, array $decisions, array $admitted): array
    {
        $paired = array_map(
            static fn (HeadDecision $decision): array => [$decision, array_find($admitted, static fn (AdmittedReviewHead $head): bool => $head->admits($project->name, $decision->change))],
            $decisions,
        );
        $rank = static fn (array $pair): int => $pair[1] instanceof AdmittedReviewHead ? (int) array_search($pair[1], $admitted, true) : count($admitted);
        usort($paired, static fn (array $one, array $other): int => $rank($one) <=> $rank($other));

        return $paired;
    }
}
