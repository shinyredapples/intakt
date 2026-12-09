<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiFeedback;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedCiFeedback;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Domain\CiLogExcerpt;
use Intakt\Plugin\GitHubForge\Domain\FailedJob;
use Intakt\Plugin\GitHubForge\Domain\FailedStep;
use Intakt\Plugin\GitHubForge\Domain\RunRevision;
use Psr\Log\LoggerInterface;

// The scan comes before any log is read, because a job that is not on a throwaway runner could print what it reaches, encoded past redaction: see docs/design/05-architecture/14-threat-model.md#ci-log-excerpts. Anything that fails on the way gives the one line, and never waits.
final readonly class GitHubFailedCiFeedback implements FailedCiFeedback
{
    public const int MAX_JOBS = 3;
    public const int MAX_CHARACTERS = 8000;

    public function __construct(
        private GitHubFailedJobs $jobs,
        private WorkflowClearance $clearance,
        private CiLogExcerpt $excerpts,
        private Redactor $redactor,
        private SecretScan $secrets,
        private LoggerInterface $logger,
    ) {
    }

    public function of(string $project, ChangeId $change, CommitId $head): CiFeedback
    {
        $failed = $this->jobs->failedOf($project, $change, $head);
        if ([] === $failed || !$this->clearsEveryRevision($project, $head, $failed)) {
            return CiFeedback::withheld(count($failed));
        }

        $lines = $this->linesOf($project, array_slice($failed, 0, self::MAX_JOBS));
        $kept = null === $lines ? null : $this->withoutCredentials($lines);

        return null === $kept || [] === $kept ? CiFeedback::withheld(count($failed)) : CiFeedback::excerpt(count($failed), $this->capped(array_map($this->excerpts->cut(...), $kept)));
    }

    // Main is always scanned, because the design clears only when the head's, main's and the merged workflows are safe; each failed run's own revision too, because that is what ran, so a run of no revision of this pull request clears nothing.
    /**
     * @param list<FailedJob> $failed
     */
    private function clearsEveryRevision(string $project, CommitId $head, array $failed): bool
    {
        $revisions = ['' => RunRevision::pushed()];
        foreach ($failed as $job) {
            if (!$job->revision instanceof RunRevision) {
                $this->logger->warning('A failed run of the head belongs to no revision of the reworked pull request, so the CI log is withheld.', ['project' => $project, 'head' => $head->hash, 'job' => $job->id]);

                return false;
            }

            $revisions[(string) $job->revision->base] = $job->revision;
        }

        return [] === array_filter($revisions, fn (RunRevision $revision): bool => !$this->clearance->clears($project, $head, $revision));
    }

    // Each log is redacted whole before its lines are chosen, so a credential that spans lines is found as one; a log that names a private key anywhere gives the one line, because a key's body can outlive its header.
    /**
     * @param list<FailedJob> $jobs
     *
     * @return list<string>|null
     */
    private function linesOf(string $project, array $jobs): ?array
    {
        $lines = [];
        foreach ($jobs as $job) {
            try {
                $log = $this->jobs->logOf($project, $job);
            } catch (ForgeReadFailed $unread) {
                $this->logger->warning('The log of a failed job could not be read, so the CI log is withheld.', ['project' => $project, 'job' => $job->id, 'reason' => $unread->getMessage()]);

                return null;
            }

            if ($this->excerpts->namesAPrivateKey($log)) {
                $this->logger->warning('The log of a failed job names a private key, so the CI log is withheld.', ['project' => $project, 'job' => $job->id]);

                return null;
            }

            $step = $this->redactor->redact(implode("\n", $this->excerpts->stepLinesOf($log, $job->failedStep)));
            $lines = [...$lines, $this->redactor->redact($this->headingOf($job)), ...$this->excerpts->failingOf(explode("\n", $step))];
        }

        return $lines;
    }

    private function headingOf(FailedJob $job): string
    {
        $step = $job->failedStep instanceof FailedStep ? sprintf(', step "%s"', $this->excerpts->cleaned($job->failedStep->name)) : '';

        return sprintf('Failed job "%s"%s:', $this->excerpts->cleaned($job->name), $step);
    }

    // A line that still holds a credential-shaped string after redaction is dropped; the whole text is scanned first, so a clean excerpt costs one scan. Every line is scanned whole, before cut() shortens it.
    /**
     * @param list<string> $lines
     *
     * @return list<string>|null
     */
    private function withoutCredentials(array $lines): ?array
    {
        try {
            if (!$this->secrets->findsSecretIn(implode("\n", $lines))) {
                return $lines;
            }

            return array_values(array_filter($lines, fn (string $line): bool => !$this->secrets->findsSecretIn($line)));
        } catch (ForgeWriteFailed $notScanned) {
            $this->logger->warning('The secret scan of a CI log excerpt failed, so the CI log is withheld.', ['reason' => $notScanned->getMessage()]);

            return null;
        }
    }

    /**
     * @param list<string> $lines
     */
    private function capped(array $lines): string
    {
        $kept = [];
        $length = 0;
        foreach ($lines as $line) {
            $length += mb_strlen($line) + 1;
            if ($length > self::MAX_CHARACTERS) {
                break;
            }
            $kept[] = $line;
        }

        return implode("\n", $kept);
    }
}
