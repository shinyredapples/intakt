<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// What a red-CI send-back tells the Developer: the excerpt only when the workflow scan cleared every job, otherwise one line with the number of failed jobs, never their names, because a job name comes from a workflow the Developer may have written: see docs/design/05-architecture/14-threat-model.md#ci-log-excerpts.
final readonly class CiFeedback
{
    private function __construct(
        public int $failedJobs,
        public ?string $excerpt,
    ) {
    }

    public static function excerpt(int $failedJobs, string $excerpt): self
    {
        return new self($failedJobs, $excerpt);
    }

    public static function withheld(int $failedJobs): self
    {
        return new self($failedJobs, null);
    }

    public function text(): string
    {
        return $this->excerpt ?? sprintf('CI failed with %d failed %s; the log is withheld, because the workflow scan did not clear every job of this change.', $this->failedJobs, 1 === $this->failedJobs ? 'job' : 'jobs');
    }
}
