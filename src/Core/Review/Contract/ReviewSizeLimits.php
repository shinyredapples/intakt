<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

final readonly class ReviewSizeLimits
{
    /**
     * @param list<ProjectSizeLimit> $limits
     */
    public function __construct(private array $limits)
    {
    }

    public function for(string $project): ReviewSizeLimit
    {
        $own = array_find($this->limits, static fn (ProjectSizeLimit $entry): bool => $entry->project === $project);

        return $own->limit ?? ReviewSizeLimit::default();
    }
}
