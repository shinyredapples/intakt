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
        $runs = array_values($group->runs);
        $newest = self::newestOf($runs, array_keys($runs));
        if (CiRunState::Cancelled !== $runs[$newest]->state || CiRunState::Failed !== $group->decidingState()) {
            return $newest;
        }

        return self::newestOf($runs, array_keys(array_filter($runs, static fn (CiRun $run): bool => CiRunState::Failed === $run->state)));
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
