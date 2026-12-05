<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The report as one text, because the session reads the lines plain code wrote and never a figure it would have to count.
#[Exclude]
final readonly class FlowReviewRequest
{
    public function __construct(
        public string $project,
        public string $report,
    ) {
    }
}
