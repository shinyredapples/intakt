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

    // The token figure from the caller, because nothing the job hands back is out of the builder's reach; the ceiling and the per-task total rest on the orchestrator's clock, so a count may only bring their stop forward.
    #[NoDiscard]
    public function progress(int $tokensUsed): BuildProgress
    {
        return new BuildProgress(
            $tokensUsed,
            $this->untrusted->contentFingerprint,
            $this->untrusted->failingTests,
            $this->untrusted->checkRunning,
            $this->untrusted->steps,
        );
    }
}
