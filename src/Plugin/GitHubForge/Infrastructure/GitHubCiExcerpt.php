<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\RedactedCiExcerpt;
use Intakt\Plugin\GitHubForge\Domain\CiRunRevisions;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Domain\EligibleJobLog;
use Intakt\Plugin\GitHubForge\Domain\FailedStepExcerpt;
use Intakt\Plugin\GitHubForge\Domain\LogCommitIds;

final readonly class GitHubCiExcerpt
{
    public function __construct(
        private WatchedRepositories $repositories,
        private GitHubCiJobs $listing,
        private GitHubRunBases $bases,
        private GitHubJobLogs $logs,
        private BuildCheckout $checkouts,
        private LoggedRunMerge $merges,
        private CiExcerptEligibility $eligibility,
        private CiLogExcerpt $excerpts,
        private Redactor $redactor,
    ) {
    }

    // Null whenever the log is not proven safe or no failed step can be cut from it, because the count alone is always safe to send back.
    public function excerptOf(FailedJobOfChange $failed): ?RedactedCiExcerpt
    {
        try {
            $excerpt = $this->failedStepOf($failed);
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|BuildCheckoutFailed|CommitIdMalformed|CommitNotRead|RepositoryAttributesRefused) {
            return null;
        }
        if (!$excerpt instanceof FailedStepExcerpt) {
            return null;
        }

        // The lines go through the redactor as one text, so a private key block that starts inside them is replaced up to its end and an unreadable text takes the marker for all of it.
        return new RedactedCiExcerpt($this->redactor->redact($excerpt->step), $this->redactor->redact(implode("\n", $excerpt->lines)));
    }

    // Anything unread or unproven answers null, because the count alone is always safe to send back.
    public function eligibleLogOf(FailedJobOfChange $failed): ?EligibleJobLog
    {
        try {
            return $this->clearedLogOf($failed);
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
    private function failedStepOf(FailedJobOfChange $failed): ?FailedStepExcerpt
    {
        $log = $this->clearedLogOf($failed);

        return $log instanceof EligibleJobLog ? $this->excerpts->of($log->job, $log->lines) : null;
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
    private function clearedLogOf(FailedJobOfChange $failed): ?EligibleJobLog
    {
        $repository = $this->repositories->addressOf($failed->project);
        $head = $failed->ci->head;
        $base = new CommitId($this->bases->baseOf($repository, $failed->change, $failed->run));
        $mirror = $this->checkouts->mirrorOf($failed->project);
        // Before the download, because a head, main or merge the scan refuses must never cost a log request.
        if (!$this->eligibility->allowsALogOfRun($mirror, $head, $base)) {
            return null;
        }

        $lines = iterator_to_array($this->logs->linesOf($repository, $this->listing->idOf($failed->job)), false);
        $named = $this->merges->idsIn($lines, $head, $base);
        $merge = $named instanceof LogCommitIds ? $this->merges->of($mirror, $named, $head) : null;

        return null !== $merge && $this->eligibility->allowsAnExcerptOfRun($mirror, new CiRunRevisions($head->hash, $base->hash, $merge))
            ? new EligibleJobLog($failed->job, $lines)
            : null;
    }
}
