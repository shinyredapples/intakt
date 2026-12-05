<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\OpenChange;

// Only the pull request's current head counts, because a red run or a review of an older head says nothing about the work that is there now.
final readonly class SentBackHead
{
    public function __construct(
        private HeadChecks $checks,
        private ChangeRequests $requests,
    ) {
    }

    /**
     * @throws ForgeReadFailed
     */
    public function isSentBack(string $project, OpenChange $change): bool
    {
        return $this->hasRedCi($project, $change) || $this->requests->areAskedOn($project, $change->id->value, $change->head);
    }

    /**
     * @throws ForgeReadFailed
     */
    private function hasRedCi(string $project, OpenChange $change): bool
    {
        $ci = $this->checks->ciStateOf($project, $change->head);

        if (!$ci->head->equals($change->head)) {
            throw new ForgeReadFailed('The forge answered the CI state of another head.');
        }

        return array_any($this->latestRunsOf($this->runsOfThisChange($ci, $change)), static fn (CiRun $run): bool => CiRunState::Failed === $run->state);
    }

    // Without the runs another pull request started, because two pull requests may share a commit, and a failure of the other one says nothing about this one; a run that names no pull request (a push run) still counts, since it ran on this head.
    /**
     * @return list<CiRun>
     */
    private function runsOfThisChange(CiState $ci, OpenChange $change): array
    {
        return array_values(array_filter($ci->runs, static fn (CiRun $run): bool => !$run->origin->change instanceof ChangeId || ChangeAddress::sameChange($run->origin->change->value, $change->id->value)));
    }

    // The newest run of each workflow, because a rerun that passed replaces the failed run it repeats.
    /**
     * @param list<CiRun> $runs
     *
     * @return list<CiRun>
     */
    private function latestRunsOf(array $runs): array
    {
        return array_values(array_filter($runs, static fn (CiRun $run): bool => !array_any($runs, static fn (CiRun $other): bool => $other->isNewerRunOf($run))));
    }
}
