<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\HandBack\Contract\RegressionRuns;

// The runs only for a bug whose regression tests ran, so the push can write both results into the pull request; the check job's seconds only once that job ran, so the step row counts it as one full check run.
final readonly class PrePushResult
{
    public function __construct(
        public ?string $failure,
        public ?RegressionRuns $runs,
        public ?int $checkSeconds = null,
    ) {
    }

    // The check job's seconds stay, because a head that the text check fails afterwards still took that full check run.
    public function failedBy(?string $failure): self
    {
        return null === $failure ? $this : new self($failure, null, $this->checkSeconds);
    }
}
