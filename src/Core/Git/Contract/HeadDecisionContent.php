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
        // The head that main was merged into when this head is that clean merge and nothing else, because the owner's answer there holds here too; null for any other head.
        public ?string $cleanMergeOf = null,
    ) {
    }
}
