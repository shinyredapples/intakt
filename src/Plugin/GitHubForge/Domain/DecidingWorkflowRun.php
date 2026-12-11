<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

// Picks the run of one workflow and event whose jobs the failed-job count reads, through the watcher's own fold, so the count follows the run that made the head red: see docs/architecture/forge-contract.md.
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

    // Only a failure, because a cancelled run is left to the watcher's origin, whose rule alone says whether it still turns the head red; a newer cancelled run hands the count back to the failure. The runs' origins leave the pull request out, so its place in a run's list does not matter.
    /**
     * @param list<CiRun> $others
     */
    public static function isSettledFailure(CiRun $run, array $others): bool
    {
        return CiRunState::Failed === $run->state
            && array_any($others, static fn (CiRun $other): bool => CiRunState::Cancelled !== $other->state && $other->isNewerRunOf($run));
    }

    // A job a failed run cancelled (a sibling stopped by fail-fast) did not fail itself. In a cancelled run it counts only when the watcher's fold over the whole head is Cancelled, because then the send-back's cause says the run was cancelled; a failure elsewhere makes the cause a failed run. No floor of 1, because the lane sends a head back with a count of 0.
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
