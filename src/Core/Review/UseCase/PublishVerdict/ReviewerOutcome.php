<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\Severity;

// One reviewer's own vote and worst finding in the verdict block, so a consumer can apply its own convergence rule per reviewer (issue #4807); lane, tier, vote and severity only, never a provider, a model or a finding's text.
final readonly class ReviewerOutcome
{
    public function __construct(
        public ReviewLane $lane,
        public Tier $tier,
        public Decision $verdict,
        // Null when the reviewer listed no finding.
        public ?Severity $highest,
    ) {
    }
}
