<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\PanelVerdict;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

// The count, not the findings, because the act list already shows the ones that matter.
final readonly class ReviewOutputVerdict
{
    public function __construct(
        public Tier $tier,
        public Decision $decision,
        public int $findings,
        // Left out when null, so a verdict no check counted reads as before proofs were reported.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?ApprovalProof $proof = null,
    ) {
    }

    public static function of(PanelVerdict $verdict): self
    {
        return new self($verdict->tier, $verdict->verdict->verdict, count($verdict->verdict->findings), $verdict->proof);
    }
}
