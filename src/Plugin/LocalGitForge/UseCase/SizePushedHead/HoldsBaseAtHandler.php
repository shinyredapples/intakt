<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\SizePushedHead;

use Intakt\Core\Lanes\Contract\HoldsBaseAt;
use Intakt\Core\Platform\Contract\AsQueryHandler;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\Infrastructure\PullRequestHeadFetch;

// Through the same base fetch as MergeBaseAtHandler, because a base read any other way could be older than the one a build merges.
#[AsQueryHandler]
final readonly class HoldsBaseAtHandler
{
    public function __construct(private PullRequestHeadFetch $fetch)
    {
    }

    public function __invoke(HoldsBaseAt $query): bool
    {
        return new LocalGitForge(LocalRepository::existingAt($query->source->repository, $query->source->base), new NameStatusParser(), fetch: $this->fetch)->holdsBaseAt($query->change, $query->head, $query->named);
    }
}
