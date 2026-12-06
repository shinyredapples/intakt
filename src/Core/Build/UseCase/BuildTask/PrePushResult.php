<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Closure;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\HandBack\Contract\RegressionRuns;

// The runs only for a bug whose regression tests ran, so the push can write both results into the pull request; the check job's seconds only once that job ran, so the step row counts it as one full check run.
final readonly class PrePushResult
{
    public function __construct(
        public ?string $failure,
        public ?RegressionRuns $runs,
        public ?int $checkSeconds = null,
        public ?OutcomeCause $cause = null,
    ) {
    }

    // The next check only after a passed one, so a failed head never reaches it; the check job's seconds stay, because a head that the next check fails still took that full check run.
    /**
     * @param Closure(): ?string $next
     */
    public function thenFailedBy(Closure $next): self
    {
        $failure = null === $this->failure ? $next() : null;

        return null === $failure ? $this : new self($failure, null, $this->checkSeconds);
    }
}
