<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\SizePushedHead;

use Intakt\Core\Lanes\Contract\HeldBaseWhen;
use Intakt\Core\Platform\Contract\AsQueryHandler;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\Infrastructure\PullRequestHeadFetch;

// Through the same base fetch as HoldsBaseAtHandler, because a clone behind its remote would miss what the base got before the asked moment.
#[AsQueryHandler]
final readonly class HeldBaseWhenHandler
{
    public function __construct(private PullRequestHeadFetch $fetch)
    {
    }

    public function __invoke(HeldBaseWhen $query): bool
    {
        return new LocalGitForge(LocalRepository::existingAt($query->source->repository, $query->source->base), new NameStatusParser(), fetch: $this->fetch)->heldBaseWhen($query);
    }
}
