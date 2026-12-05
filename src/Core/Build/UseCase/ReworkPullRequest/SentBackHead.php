<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\FailedCheck;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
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

    // Each name once, because two failed runs of one workflow (a push and a pull request run) name one check to fix.
    /**
     * @return list<FailedCheck>
     *
     * @throws ForgeReadFailed
     */
    public function failedChecksOf(string $project, OpenChange $change): array
    {
        $names = array_unique(array_map(static fn (CiRun $run): string => $run->origin->name, $this->failedRunsOf($project, $change)));

        return array_map(static fn (string $name): FailedCheck => new FailedCheck($name), array_values($names));
    }

    /**
     * @throws ForgeReadFailed
     */
    private function hasRedCi(string $project, OpenChange $change): bool
    {
        return [] !== $this->failedRunsOf($project, $change);
    }

    /**
     * @return list<CiRun>
     *
     * @throws ForgeReadFailed
     */
    private function failedRunsOf(string $project, OpenChange $change): array
    {
        $ci = $this->checks->ciStateOf($project, $change->head);

        if (!$ci->head->equals($change->head)) {
            throw new ForgeReadFailed('The forge answered the CI state of another head.');
        }

        return array_values(array_filter($this->latestRunsOf($this->runsOfThisChange($ci, $change)), static fn (CiRun $run): bool => CiRunState::Failed === $run->state));
    }

    // Without the runs another pull request started, because two pull requests may share a commit, and a failure of the other one says nothing about this one. Each kept run of this pull request is named as the forge lists the pull request, because a rerun replaces a run of the same origin only, and the forge may spell one pull request in two ways.
    /**
     * @return list<CiRun>
     */
    private function runsOfThisChange(CiState $ci, OpenChange $change): array
    {
        return array_map(
            static fn (CiRun $run): CiRun => $run->origin->change instanceof ChangeId ? new CiRun(new CiRunOrigin($run->origin->name, $run->origin->event, $change->id), $run->state, $run->startedAt, $run->number) : $run,
            array_values(array_filter($ci->runs, fn (CiRun $run): bool => $this->isOfThisChange($run->origin, $change))),
        );
    }

    // A run that names no pull request counts only as a push run or another run on the head itself; a pull request run without its pull request is a fork's, which the forge does not name, so it is some other pull request's.
    private function isOfThisChange(CiRunOrigin $origin, OpenChange $change): bool
    {
        return $origin->change instanceof ChangeId
            ? ChangeAddress::sameChange($origin->change->value, $change->id->value)
            : !$origin->isOfAnUnnamedPullRequest();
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
