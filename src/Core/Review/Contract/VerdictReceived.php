<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

final readonly class VerdictReceived
{
    public function __construct(
        public string $round,
        public string $reviewer,
        public string $role,
        public Tier $tier,
        public Decision $decision,
        public int $findings,
        public ProjectMode $mode,
        // Why a blocked verdict blocks, so the dashboard names it; left out when null (any other verdict), so such a row reads like one written before reasons were recorded.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?string $reason = null,
        // The router model that answered and the configured model it stood in for, when a pinned fallback answered, because that owes no catch-up row and the row would otherwise name only the configured model; left out when null, so a normal answer's row reads as before.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?string $fallbackModel = null,
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?string $fallbackFor = null,
        // What showed that an approval read the change, so the review page and intakt:review name it; left out when null (no check counted the verdict), so such a row reads like one written before proofs were recorded.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?ApprovalProof $proof = null,
    ) {
    }
}
