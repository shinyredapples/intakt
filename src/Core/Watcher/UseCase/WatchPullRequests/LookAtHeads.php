<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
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
    ) {
    }

    // Admitted after the decisions and before the settlement, so a green head starts only when the lane admits it now; offered first, so a head the lane parked or no longer holds can be admitted in this tick.
    public function lookAtDue(WatchedProject $project): void
    {
        $this->locks->whileHoldingDue($project->name, function (array $heads) use ($project): void {
            $heads = $this->notHandedOver($project, $heads);
            $decisions = $this->decisions->of($project->name, $heads);
            $this->settle->offerEach($project, $decisions);
            $this->settle->settleEach($project, $decisions, $this->admitted($project, $heads));
        });
    }

    // Left pending without a CI read, because the lane admits no handed-over head; a push replaces the entry, a close forgets the head and the Maintainer's return makes the next tick read it again.
    /**
     * @param list<OpenChange> $heads
     *
     * @return list<OpenChange>
     */
    private function notHandedOver(WatchedProject $project, array $heads): array
    {
        return array_values(array_filter($heads, fn (OpenChange $head): bool => !$this->handedOver($project, $head)));
    }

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

    // Only the changes this tick holds, because an admission chooses its heads again, which would make stale the admission another tick's start of a head it holds is still taking.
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
            return $this->lane->admit($project->name, array_map(static fn (OpenChange $head): ChangeId => $head->id, $heads));
            // Boundary: records the failed admission and settles the heads without it, so red, pending and failed heads never wait for the lane and every green head stays due for the next tick.
        } catch (Throwable $failure) {
            $this->logger->error('The review lane could not admit heads, so no green head starts this tick.', ['project' => $project->name, 'exception' => $failure]);

            return [];
        }
    }
}
