<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\CheckTestReport;
use Intakt\Plugin\Forge\Contract\CheckTestReports;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Override;

// From the job's log, because the `tests` gate's line there is the only place that keeps what `bin/check` measured in CI after a check that passed.
final readonly class GitHubCheckTestReports implements CheckTestReports
{
    public function __construct(
        private GitHubCiJobs $ci,
        private GitHubJobLogs $logs,
        private TestsGateLine $line,
        private WatchedRepositories $repositories,
    ) {
    }

    #[Override]
    public function reportOf(string $project, MainCiRun $run): ?CheckTestReport
    {
        $repository = $this->repositories->addressOf($project);
        $check = $this->ci->checkJobOf($repository, $run);

        return null === $check ? null : $this->line->reportIn($this->logs->linesOf($repository, $this->ci->idOf($check)));
    }
}
