<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

final readonly class FailedJobsResult
{
    public function __construct(
        public int $count,
        public ?CiExcerpt $excerpt,
    ) {
    }
}
