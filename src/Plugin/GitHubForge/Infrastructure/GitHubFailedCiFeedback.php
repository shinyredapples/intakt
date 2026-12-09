<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Plugin\Forge\Contract\CiFeedback;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedCiFeedback;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Domain\CiLogExcerpt;
use Intakt\Plugin\GitHubForge\Domain\FailedJob;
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

    public function of(string $project, CommitId $head): CiFeedback
    {
        $failed = $this->jobs->failedOf($project, $head);
        if ([] === $failed || !$this->clearance->clears($project, $head)) {
            return CiFeedback::withheld(count($failed));
        }

        $lines = $this->linesOf($project, array_slice($failed, 0, self::MAX_JOBS));
        $kept = null === $lines ? null : $this->withoutCredentials($lines);

        return null === $kept || [] === $kept ? CiFeedback::withheld(count($failed)) : CiFeedback::excerpt(count($failed), $this->capped($kept));
    }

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

            $lines = [...$lines, $this->headingOf($job), ...$this->excerpts->linesOf($log)];
        }

        return array_map($this->redactor->redact(...), $lines);
    }

    private function headingOf(FailedJob $job): string
    {
        $step = null === $job->failedStep ? '' : sprintf(', step "%s"', $this->excerpts->cleaned($job->failedStep));

        return sprintf('Failed job "%s"%s:', $this->excerpts->cleaned($job->name), $step);
    }

    // A line that still holds a credential-shaped string after redaction is dropped; the whole text is scanned first, so a clean excerpt costs one scan.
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
