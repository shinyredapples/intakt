<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Valid;

// The typed answer of the weekly flow review: findings only, because the session acts on nothing and plain code decides what becomes of each; excluded because structured output builds it, not the container.
#[Exclude]
final readonly class FlowReviewAnswer
{
    /**
     * @param list<FlowFinding> $findings
     */
    public function __construct(
        #[Count(max: 20)]
        #[Valid]
        #[Schema(description: 'One finding per measured cause, each with cause, change and check; empty when the report shows nothing to change.')]
        public array $findings,
    ) {
    }
}
