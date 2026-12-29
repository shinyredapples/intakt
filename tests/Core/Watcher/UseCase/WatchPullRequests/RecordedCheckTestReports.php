<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\CheckTestReport;
use Intakt\Plugin\Forge\Contract\CheckTestReports;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Override;

// Answers with the report recorded for a run and keeps every run it was asked about, so a test sees that a fast check costs no log.
final class RecordedCheckTestReports implements CheckTestReports
{
    /** @var array<int, CheckTestReport> */
    public array $byRun = [];

    /** @var list<MainCiRun> */
    public array $asked = [];

    public ForgeReadFailed|ForgeRateLimited|null $failure = null;

    #[Override]
    public function reportOf(string $project, MainCiRun $run): ?CheckTestReport
    {
        $this->asked[] = $run;

        return null === $this->failure ? $this->byRun[$run->id] ?? null : throw $this->failure;
    }
}
