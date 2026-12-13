<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

// Through the watcher's own fold, so the failed-job count follows the run that made the head red: see docs/architecture/forge-contract.md.
final readonly class DecidingWorkflowRun
{
    // The newest run decides, unless it was cancelled and the fold still finds a failure: then the newest failed run does.
    public static function indexIn(CiState $group): int
    {
        $runs = $group->runs;
        $newest = self::newestOf($runs, array_keys($runs));
        if (CiRunState::Cancelled !== $runs[$newest]->state || CiRunState::Failed !== $group->decidingState()) {
            return $newest;
        }

        return self::newestOf($runs, array_keys(array_filter($runs, static fn (CiRun $run): bool => CiRunState::Failed === $run->state)));
    }

    // Only a failure, because the watcher's origin alone says whether a cancelled run still turns the head red. The origins leave the pull request out, so its place in a run's list does not matter.
    /**
     * @param list<CiRun> $others
     */
    public static function isSettledFailure(CiRun $run, array $others): bool
    {
        return CiRunState::Failed === $run->state
            && array_any($others, static fn (CiRun $other): bool => CiRunState::Cancelled !== $other->state && $other->isNewerRunOf($run));
    }

    // Not in a failed run, because a job it cancelled (fail-fast) did not fail itself; in a cancelled run only when the lane's state is Cancelled, because that is the cause the send-back names.
    public static function countsCancelledJobs(CiRunState $run, ?CiRunState $head): bool
    {
        return CiRunState::Cancelled === $run && CiRunState::Cancelled === $head;
    }

    /**
     * @param list<CiRun> $runs
     * @param list<int>   $among
     */
    private static function newestOf(array $runs, array $among): int
    {
        return array_find($among, static fn (int $index): bool => !array_any($among, static fn (int $other): bool => $runs[$other]->isNewerRunOf($runs[$index])))
            ?? throw new ForgeReadFailed('GitHub listed no run of a workflow and event to decide.');
    }
}
