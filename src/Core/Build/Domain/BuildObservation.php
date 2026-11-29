<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class BuildObservation
{
    public function __construct(
        public TrustedBuildFigures $trusted,
        public UntrustedBuildFigures $untrusted,
    ) {
    }

    // Both token figures from the caller, because they decide the runaway ceiling and the per-task total, and nothing the job hands back is out of the builder's reach; the untrusted usage may only feed the allowance.
    #[NoDiscard]
    public function progress(int $tokensUsed, int $taskTokensUsed): BuildProgress
    {
        return new BuildProgress(
            $tokensUsed,
            $taskTokensUsed,
            $this->untrusted->contentFingerprint,
            $this->untrusted->failingTests,
            $this->untrusted->checkRunning,
        );
    }
}
