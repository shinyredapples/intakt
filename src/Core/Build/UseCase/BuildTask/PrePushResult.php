<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Closure;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\HandBack\Contract\RegressionRuns;

// The runs only for a bug whose regression tests ran, so the push can write both results into the pull request; the check job's seconds only once that job ran, so the step row counts it as one full check run; a cause only for a failure that judged the head, never for a check that could not run.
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
     * @param Closure(): ?PrePushResult $next
     */
    public function thenFailedBy(Closure $next): self
    {
        $failed = null === $this->failure ? $next() : null;

        if (null === $failed || null === $failed->failure) {
            return $this;
        }

        return new self($failed->failure, null, $this->checkSeconds, $failed->cause);
    }
}
