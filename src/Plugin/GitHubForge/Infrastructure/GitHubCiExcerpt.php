<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\CiRunRevisions;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Domain\EligibleJobLog;
use Intakt\Plugin\GitHubForge\Domain\LogCommitIds;

// Inside the plugin until #5106 (part 2 of #4895) redacts and publishes the result as its first caller, so the forge's public answer stays the count of failed jobs.
final readonly class GitHubCiExcerpt
{
    public function __construct(
        private WatchedRepositories $repositories,
        private GitHubFailedJobs $failedJobs,
        private GitHubCiJobs $listing,
        private GitHubRunBases $bases,
        private GitHubJobLogs $logs,
        private BuildCheckout $checkouts,
        private LoggedRunMerge $merges,
        private CiExcerptEligibility $eligibility,
    ) {
    }

    // Anything unread or unproven answers null, because the count alone is always safe to send back.
    public function eligibleLogOf(string $project, ChangeId $change, CiState $ci): ?EligibleJobLog
    {
        try {
            return $this->clearedLogOf($project, $change, $ci);
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|BuildCheckoutFailed|CommitIdMalformed|CommitNotRead|RepositoryAttributesRefused) {
            return null;
        }
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     * @throws BuildCheckoutFailed
     * @throws CommitIdMalformed
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function clearedLogOf(string $project, ChangeId $change, CiState $ci): ?EligibleJobLog
    {
        $repository = $this->repositories->addressOf($project);
        $candidate = array_first($this->failedJobs->failedJobsOfChange($repository, $change, $ci));
        if (null === $candidate) {
            return null;
        }

        $head = $ci->head;
        $base = new CommitId($this->bases->baseOf($repository, $change, $candidate['run']));
        $lines = iterator_to_array($this->logs->linesOf($repository, $this->listing->idOf($candidate['job'])), false);
        $mirror = $this->checkouts->mirrorOf($project);
        $named = $this->merges->idsIn($lines, $head, $base);
        $merge = $named instanceof LogCommitIds ? $this->merges->of($mirror, $named, $head) : null;
        if (null === $merge) {
            return null;
        }

        $run = new CiRunRevisions($head->hash, $base->hash, $merge);

        return $this->merges->isTheOnlyMergeOf($mirror, $run) && $this->eligibility->allowsAnExcerptOfRun($mirror, $run)
            ? new EligibleJobLog($candidate['job'], $lines)
            : null;
    }
}
