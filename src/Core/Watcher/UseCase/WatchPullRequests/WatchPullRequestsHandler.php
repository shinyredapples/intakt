<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\CycleHandOverCatchUp;
use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Intakt\Core\ReviewerForLoop\Contract\ProjectModes;
use Intakt\Core\Watcher\Contract\ListingInProgress;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Throwable;

#[AsCommandHandler]
final readonly class WatchPullRequestsHandler
{
    public function __construct(
        private WatchedProjects $projects,
        private ChangedHeads $changed,
        private LookAtHeads $heads,
        private StatusMirrors $statuses,
        private Connectivity $connectivity,
        private CycleHandOverCatchUp $handOvers,
        private ProjectModes $modes,
    ) {
    }

    /**
     * @throws ForgeReadFailed
     * @throws WatcherEventNotRecorded
     * @throws Throwable
     */
    public function __invoke(WatchPullRequests $tick): void
    {
        if ($this->networkIsDown()) {
            return;
        }

        $project = $this->projects->named($tick->project);

        $this->statuses->reconcileAfter($project, fn () => $this->lookAtHeads($project));
        $this->catchUpHandOvers($project);
    }

    // The whole tick waits, because every read of it goes to the forge and would only fail; the heads stay due as they were and the next tick after the outage looks at them.
    private function networkIsDown(): bool
    {
        return Reachability::Offline === $this->connectivity->reachability();
    }

    private function lookAtHeads(WatchedProject $project): void
    {
        try {
            $this->changed->enqueue($project->name);
        } catch (ListingInProgress) {
            // Skipped because the running listing reports for itself and the next tick comes soon.
            return;
        } catch (ForgeRateLimited) {
            // Not ended here, because the CI reads of the queued heads are essential and the forge answers them from its reserve; one the forge's own pause refuses makes its head wait for the reset in HeadBackOff.
        }

        $this->heads->lookAtDue($project);
    }

    // On every pass and apart from the looks, because a head handed over before its publication was built gets no push, no free slot and no look that would bring its answer.
    private function catchUpHandOvers(WatchedProject $project): void
    {
        if (ProjectMode::ReviewerForLoop === $this->modes->of($project->name)) {
            $this->handOvers->catchUpIn($project->name);
        }
    }
}
