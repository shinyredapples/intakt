<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Review\Contract\ChangeRequests;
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

        return array_any($this->latestRunsOf($ci), static fn (CiRun $run): bool => CiRunState::Failed === $run->state);
    }

    // The newest run of each workflow, because a rerun that passed replaces the failed run it repeats.
    /**
     * @return list<CiRun>
     */
    private function latestRunsOf(CiState $ci): array
    {
        return array_values(array_filter($ci->runs, static fn (CiRun $run): bool => !array_any($ci->runs, static fn (CiRun $other): bool => $other->isNewerRunOf($run))));
    }
}
