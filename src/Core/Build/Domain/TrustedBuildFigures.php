<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Apart from the builder's figures, because only what the builder cannot forge may stand here: the orchestrator's clock. No token count, because every count the job hands back is the builder's to write.
#[Exclude]
final readonly class TrustedBuildFigures
{
    public function __construct(
        public DateTimeImmutable $observedAt,
    ) {
    }
}
