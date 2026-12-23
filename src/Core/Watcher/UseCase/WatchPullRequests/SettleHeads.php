<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\AdmittedBy;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\OpenChange;

final readonly class SettleHeads
{
    public function __construct(
        private SettleHead $settle,
        private RoundStarts $starts,
        private HeadBackOff $backOff,
        private HeadDecisions $decisions,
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
        foreach ($this->inTheLanesOrder($project, $decisions, $admitted) as [$decision, $admission]) {
            $decision = AdmittedBy::Age === $admission?->admittedBy() ? $this->decisions->startingByAge($decision) : $decision;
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

    // Without the check of earlier heads, because that one reads the repository, which just failed to give this head.
    /**
     * @throws VerdictsWithdrawalRefused
     */
    public function withdrawOwedOf(WatchedProject $project, OpenChange $head): void
    {
        $this->settle->withdrawOwed($project, $head);
    }

    // Ordered by the lane's admission, not by the watcher's reads, because a rerun between the two reads can leave a head the watcher read green admitted only by age, and the lane puts a blocker first, then finished CI, then age; the round start counts the slots again, so the order decides who starts when one is taken meanwhile. Heads the lane did not admit come last in the watcher's order.
    /**
     * @param list<HeadDecision>       $decisions
     * @param list<AdmittedReviewHead> $admitted
     *
     * @return list<array{HeadDecision, ?AdmittedReviewHead}>
     */
    private function inTheLanesOrder(WatchedProject $project, array $decisions, array $admitted): array
    {
        $settled = array_map(fn (HeadDecision $decision): array => [$decision, $this->admissionOf($project, $decision, $admitted)], $decisions);
        $place = static fn (?AdmittedReviewHead $admission): int => $admission instanceof AdmittedReviewHead ? (int) array_search($admission, $admitted, true) : count($admitted);
        usort($settled, static fn (array $one, array $other): int => $place($one[1]) <=> $place($other[1]));

        return $settled;
    }

    // Matched by project, change and commit, so an admission of another head of the change never starts this one; and by what the watcher read, because the lane reads CI after it: finished CI admits only a head read green, age only a head read green or pending, never one read red or cancelled.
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
                && in_array($decision->admission, self::readsAdmittedBy($head->admittedBy()), true),
        );
    }

    /**
     * @return list<HeadAdmission>
     */
    private static function readsAdmittedBy(AdmittedBy $reason): array
    {
        return match ($reason) {
            AdmittedBy::FinishedCi => [HeadAdmission::Green],
            AdmittedBy::Age => [HeadAdmission::Green, HeadAdmission::Pending],
        };
    }
}
