<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use Intakt\Plugin\Language\Contract\DependencyDecision;

// Read by plain code from a pushed head, because no model output decides what goes to the owner.
final readonly class HeadDecisionContent
{
    public function __construct(
        public ProtectedDiff $protected,
        public DependencyDecision $dependencies,
    ) {
    }
}
