<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

final readonly class ReviewSizeLimits
{
    /**
     * @param array<int|string, ReviewSizeLimit> $limits
     */
    public function __construct(private array $limits)
    {
    }

    public function for(string $project): ReviewSizeLimit
    {
        return $this->limits[$project] ?? ReviewSizeLimit::default();
    }
}
