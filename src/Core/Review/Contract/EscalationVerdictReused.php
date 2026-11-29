<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

// Excluded because the PHPStan rule intakt.flagParameter accepts the boolean `settledQueued` only as data a readonly value object marked #[Exclude] stores.
#[Exclude]
final readonly class EscalationVerdictReused
{
    public function __construct(
        public string $round,
        public string $finding,
        public string $key,
        public EscalationOutcome $outcome,
        // The round whose escalation review gave the verdict, so the reuse can be traced back to it.
        public string $verdictRound,
        // True when the escalation handler recorded it for a queued escalation, and left out by the judging's reuse, because only a rejection the handler settled starts the head's re-review.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?bool $settledQueued = null,
    ) {
    }
}
