<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiFailureExcerpt;
use Intakt\Plugin\Forge\Contract\CiFailureExcerpts;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Domain\FailedStepExcerpt;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Exception\ExceptionInterface;

// The workflow scan comes before any log is asked for, so a head whose runners are not cleared never has its log read at all.
final readonly class GitHubCiFailureExcerpts implements CiFailureExcerpts
{
    // A few failed jobs at most, because the excerpt is to name the failure, not to replay the run.
    public const int MAX_JOBS = 3;

    public function __construct(
        private BuildCheckout $checkouts,
        private MirrorWorkflows $workflows,
        private MainWorkflowHistory $history,
        private CiScan $scan,
        private GitHubFailedJobs $failedJobs,
        private GitHubJobLogs $logs,
        private CiLogExcerpt $excerpts,
        private Redaction $redaction,
        private LoggerInterface $logger,
    ) {
    }

    #[Override]
    public function excerptOf(string $project, ChangeId $change, CommitId $head): ?CiFailureExcerpt
    {
        // A process failure is the scan's git timing out, which fails closed like any other read.
        try {
            $states = $this->mainStatesOnThrowawayRunners($project, $head);

            return [] === $states ? null : $this->excerptRead($project, $change, $head, $states);
        } catch (BuildCheckoutFailed|CommitNotRead|RepositoryAttributesRefused|ExceptionInterface|ChangeNotFound|ForgeReadFailed|ForgeRateLimited $failure) {
            $this->logger->info('No CI log excerpt for a red head, so its send-back carries the count of failed jobs.', ['project' => $project, 'change' => $change->value, 'head' => $head->hash, 'reason' => $failure->getMessage()]);

            return null;
        }
    }

    // Risky at all, not only a risky CI change, because a risky workflow the head left unchanged still ran on its push.
    /**
     * @return list<string> the main states whose workflows the scan cleared, none when it did not
     *
     * @throws BuildCheckoutFailed
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function mainStatesOnThrowawayRunners(string $project, CommitId $head): array
    {
        $mirror = $this->checkouts->mirrorOf($project);
        if ($this->scan->of($this->workflows->of($mirror, $head->hash))->isRisky()) {
            return [];
        }

        // After the scan, so its main is one the history covers: a run may have merged the head with an earlier main, whose workflows must match.
        return $this->history->statesHeldStillSince($mirror, $head->hash);
    }

    /**
     * @param list<string> $states
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function excerptRead(string $project, ChangeId $change, CommitId $head, array $states): ?CiFailureExcerpt
    {
        $runs = $this->failedJobs->failedRunsOf($project, $change, $head);
        // Every run before any job is read, because a main fetched after the mirror (a workflow added since) is none of the cleared states.
        if (!array_all($runs, static fn (FailedRun $run): bool => in_array($run->base, $states, true))) {
            return null;
        }

        $jobs = [];
        foreach ($runs as $run) {
            $jobs = [...$jobs, ...$this->failedJobs->failedJobsIn($run)];
        }

        $shown = [];
        foreach (array_slice($jobs, 0, self::MAX_JOBS) as $job) {
            $excerpt = $this->excerpts->of($job, $this->logs->linesOf($project, $this->idOf($job)));
            if ($excerpt instanceof FailedStepExcerpt) {
                $shown[] = $this->shown($excerpt);
            }
        }

        // Redacted as one text, because a key block or a header can run over several lines.
        return [] === $shown ? null : new CiFailureExcerpt($this->redaction->redact(implode("\n\n", $shown)));
    }

    /**
     * @param array<mixed> $job
     *
     * @throws ForgeReadFailed
     */
    private function idOf(array $job): int
    {
        $id = $job['id'] ?? null;

        return is_int($id) && $id > 0 ? $id : throw new ForgeReadFailed('GitHub listed a failed job without a positive "id".');
    }

    private function shown(FailedStepExcerpt $excerpt): string
    {
        return implode("\n", ['Failed step: '.$excerpt->step, ...$excerpt->lines]);
    }
}
