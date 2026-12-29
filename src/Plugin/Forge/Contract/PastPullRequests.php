<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Whether the list reached the project's first pull request travels with it, because a count over a cut list is only a minimum.
#[Exclude]
final readonly class PastPullRequests
{
    /**
     * @param list<PastPullRequest> $all
     */
    public function __construct(
        public array $all,
        public bool $complete,
    ) {
    }
}
