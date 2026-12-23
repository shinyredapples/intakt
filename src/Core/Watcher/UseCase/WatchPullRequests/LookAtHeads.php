<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class LookAtHeads
{
    public function __construct(
        private HeadLocks $locks,
        private HeadDecisions $decisions,
        private ReviewLaneAdmission $lane,
        private SettleHeads $settle,
        private LoggerInterface $logger,
        private ReviewSlots $slots,
        private PushedHeadSizing $sizing,
        private HeadBackOff $backOff,
    ) {
    }

    // Admitted after the decisions and before the settlement, so a green head starts only when the lane admits it now; offered first, so a head the lane parked or no longer holds can be admitted in this tick.
    public function lookAtDue(WatchedProject $project): void
    {
        $this->locks->whileHoldingDue($project->name, function (array $heads) use ($project): void {
            $handedOver = array_values(array_filter($heads, fn (OpenChange $head): bool => $this->handedOver($project, $head)));
            $this->settle->retryOwedOf($project, $handedOver);
            $heads = array_values(array_filter($heads, static fn (OpenChange $head): bool => !in_array($head, $handedOver, true)));
            $heads = array_values(array_filter($heads, fn (OpenChange $head): bool => true === $this->backOff->tryAlone($project->name, $head, fn (): bool => $this->withinSizeLimit($project, $head))));
            $decisions = $this->decisions->of($project->name, $heads);
            $this->settle->offerEach($project, $decisions);
            $this->settle->settleEach($project, $decisions, $this->admitted($project, $heads));
        });
    }

    // A handed-over head is left pending without a CI read, because the lane admits no handed-over head; a push replaces the entry, a close forgets the head and the Maintainer's return makes the next tick read it again.

    private function handedOver(WatchedProject $project, OpenChange $head): bool
    {
        try {
            return $this->lane->handedOver($project->name, $head->id, $head->head);
            // Boundary: a failed lookup leaves that head alone pending and unread, because it may be handed over, and the other heads of the tick go on.
        } catch (Throwable $failure) {
            $this->logger->warning('Could not read whether the review lane handed a head over, so it stays pending for the next tick.', ['project' => $project->name, 'change' => $head->id->value, 'head' => $head->head->hash, 'exception' => $failure]);

            return true;
        }
    }

    // Before any CI read, send-back or admission, so a head past the split tier is neither reviewed nor sent back, and one that cannot be measured starts nothing and backs off like any head that fails.
    /**
     * @throws Throwable
     */
    private function withinSizeLimit(WatchedProject $project, OpenChange $head): bool
    {
        try {
            return $this->sizing->screen($project->name, $head->id, $head->head)->mayProceed();
            // Boundary: sends the withdrawal the head owes and rethrows, because no settling follows for a head without a size, yet an approval already on the forge must go; in one step, so a tick counts one failure, and a refused withdrawal is the one reported.
        } catch (Throwable $unmeasured) {
            $this->settle->withdrawOwedOf($project, $head);

            throw $unmeasured;
        }
    }

    // Only the changes this tick holds, because an admission chooses its heads again, which would make stale the admission another tick's start of a head it holds is still taking. With the review slots free now, install-wide; the round start counts them again, because another project's tick may fill one first.
    /**
     * @param list<OpenChange> $heads
     *
     * @return list<AdmittedReviewHead>
     */
    private function admitted(WatchedProject $project, array $heads): array
    {
        if ([] === $heads) {
            return [];
        }

        try {
            return $this->lane->admit($project->name, array_map(static fn (OpenChange $head): ChangeId => $head->id, $heads), $this->slots->free());
            // Boundary: records the failed admission and settles the heads without it, so red, pending and failed heads never wait for the lane and every green head stays due for the next tick.
        } catch (Throwable $failure) {
            $this->logger->error('The review lane could not admit heads, so no green head starts this tick.', ['project' => $project->name, 'exception' => $failure]);

            return [];
        }
    }
}
