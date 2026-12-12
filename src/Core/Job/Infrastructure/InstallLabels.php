<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobServices;

// The labels of one install's job resources, so what is stamped at create and what a sweep takes as its own follow one rule.
final readonly class InstallLabels
{
    public function __construct(private string $install)
    {
    }

    /**
     * @param array<mixed> $labels
     *
     * @return array<mixed>
     */
    public function onto(array $labels): array
    {
        return [...$labels, JobServices::INSTALL_LABEL => $this->install];
    }

    // Skipped unless Intakt could have written the job label, because only then does a lock decide the resource's fate. One without an install label is taken only in the scope with unlabeled resources, because it predates the label and during an upgrade it may belong to an older install still running jobs on the same engine, so only the owner's explicit sweep after every install runs this version removes it.
    public function jobOf(mixed $listed, SweepScope $scope = SweepScope::ThisInstall): ?JobId
    {
        $labels = is_array($listed) && is_array($listed['Labels'] ?? null) ? $listed['Labels'] : [];
        $job = $labels[JobServices::JOB_LABEL] ?? null;

        if (!is_string($job) || !JobId::isValid($job)) {
            return null;
        }

        if (!array_key_exists(JobServices::INSTALL_LABEL, $labels)) {
            return SweepScope::WithUnlabeled === $scope ? new JobId($job) : null;
        }

        if ($this->install !== $labels[JobServices::INSTALL_LABEL]) {
            return null;
        }

        return new JobId($job);
    }
}
