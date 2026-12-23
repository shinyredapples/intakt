<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Build\Contract\ReworkHolds;
use Intakt\Core\Maintainer\Contract\MainAudits;
use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Platform\Contract\AsCommandHandler;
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
        private MainChecks $mainChecks,
        private PullRequestChecks $pullRequestChecks,
        private ReworkHolds $holds,
        private MainAudits $mainAudits,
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
        // Before the heads, so a tick whose head work fails still records the durations; a failure of their own only logs.
        $this->mainChecks->recordNewOf($project);
        $this->pullRequestChecks->recordNewOf($project);
        // Every tick, not only one whose listing changed, because a move of main changes no pull request; never into a review of the unchanged head, which can only change through a build.
        $this->holds->releaseWhereMainMoved($project->name);

        try {
            $this->statuses->reconcileAfter($project, fn () => $this->lookAtHeads($project));
        } finally {
            // In the tick, because it runs in every install that watches a project, also in one that only reviews. After the heads, because it lists the pull requests too and must not take the one listing the forge's reserve leaves a tick; also when the heads failed, because main's advisory does not wait for them.
            $this->mainAudits->auditWhereItsCiFails($project->name);
        }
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
}
