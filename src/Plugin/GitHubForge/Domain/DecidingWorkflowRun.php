<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

// Through the watcher's own fold, so the count follows the run that made the head red.
final readonly class DecidingWorkflowRun
{
    // The newest failed run instead of a cancelled newest one, when the fold still finds a failure, so the count matches ci_failed.
    public static function indexIn(CiState $group): int
    {
        $runs = $group->runs;
        $newest = self::newestOf($runs, array_keys($runs));
        if (CiRunState::Cancelled !== $runs[$newest]->state || CiRunState::Failed !== $group->decidingState()) {
            return $newest;
        }

        return self::newestOf($runs, array_keys(array_filter($runs, static fn (CiRun $run): bool => CiRunState::Failed === $run->state)));
    }

    // Only a failure, because the watcher's origin alone decides a cancelled run.
    /**
     * @param list<CiRun> $others
     */
    public static function isSettledFailure(CiRun $run, array $others): bool
    {
        return CiRunState::Failed === $run->state
            && array_any($others, static fn (CiRun $other): bool => CiRunState::Cancelled !== $other->state && $other->isNewerRunOf($run));
    }

    // Only under a cancelled cause, because a job a failed run cancelled (fail-fast) did not fail itself.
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
