<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\CheckTestReport;
use Intakt\Plugin\Forge\Contract\CheckTestReports;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\GatesTestPass;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Plugin\Forge\Contract\SlowTestFile;
use Psr\Log\LoggerInterface;

// What the slow-check issue says about the tests of one run (#5431), shared by main and the pull requests, so both reports explain a slow check in the same words.
final readonly class SlowCheckDetails
{
    public function __construct(
        private CheckTestReports $reports,
        private LoggerInterface $logger,
    ) {
    }

    // A log that cannot be read is said in the text instead of holding the issue back, because the alert must reach the owner also when a log is gone for good; a rate limit ends by itself, so it is thrown and the report waits for a later tick.
    /**
     * @throws ForgeRateLimited
     */
    public function of(string $project, MainCiRun $run): string
    {
        try {
            $report = $this->reports->reportOf($project, $run);
        } catch (ForgeReadFailed $failure) {
            $this->logger->warning('The slow-check issue of {project} leaves out the slowest test files of CI run {run} (attempt {attempt}), because its log could not be read.', ['project' => $project, 'run' => $run->id, 'attempt' => $run->attempt, 'exception' => $failure]);

            $report = null;
        }

        return $report instanceof CheckTestReport ? $this->textOf($report, $run) : sprintf('The slowest test files of CI run %d (attempt %d), and whether its gates test pass ran, are not known: its log could not be read or holds no result of the tests.', $run->id, $run->attempt);
    }

    private function textOf(CheckTestReport $report, MainCiRun $run): string
    {
        $pass = match ($report->gatesPass) {
            GatesTestPass::Ran => 'The gates test pass ran.',
            GatesTestPass::Skipped => 'The gates test pass was skipped.',
            GatesTestPass::InAnotherJob => 'The gates test pass runs in the `gate-tests` job.',
            GatesTestPass::Unknown => 'The log does not say whether the gates test pass ran.',
        };

        if ([] === $report->slowest) {
            return sprintf('The log of CI run %d (attempt %d) names no test files. %s', $run->id, $run->attempt, $pass);
        }

        $files = array_map(static fn (SlowTestFile $slow): string => sprintf('- `%s`: %.1F seconds', $slow->file, $slow->seconds), $report->slowest);

        return sprintf("The slowest test files of CI run %d (attempt %d):\n\n%s\n\n%s", $run->id, $run->attempt, implode("\n", $files), $pass);
    }
}
