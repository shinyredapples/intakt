<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\SizePushedHead;

use Intakt\Core\Lanes\Contract\MergeBaseAt;
use Intakt\Core\Platform\Contract\AsQueryHandler;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\Infrastructure\PullRequestHeadFetch;

// Against the base as the review would fetch it, because a size recorded for an older base says nothing about the change a review reads now.
#[AsQueryHandler]
final readonly class MergeBaseAtHandler
{
    public function __construct(private PullRequestHeadFetch $fetch)
    {
    }

    public function __invoke(MergeBaseAt $query): CommitId
    {
        return new LocalGitForge(LocalRepository::existingAt($query->source->repository, $query->source->base), new NameStatusParser(), fetch: $this->fetch)->mergeBaseAt($query->change, $query->head);
    }
}
