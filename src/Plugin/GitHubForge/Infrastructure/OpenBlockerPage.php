<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Built per read, so the container has no reason to hold it; the next-page flag is the Link header's word, kept beside the pull requests it came with.
#[Exclude]
final readonly class OpenBlockerPage
{
    /**
     * @param list<int> $pullRequests
     */
    public function __construct(
        public array $pullRequests,
        public bool $hasNextPage,
    ) {
    }
}
