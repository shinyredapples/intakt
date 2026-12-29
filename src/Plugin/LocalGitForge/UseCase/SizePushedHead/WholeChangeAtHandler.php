<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\SizePushedHead;

use Intakt\Core\Lanes\Contract\WholeChange;
use Intakt\Core\Lanes\Contract\WholeChangeAt;
use Intakt\Core\Platform\Contract\AsQueryHandler;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\Infrastructure\PullRequestHeadFetch;

// Read as the review reads it (LocalChangeReview::startAt()), at the commit and never at the branch's newest head, so a push during the read cannot put another commit's size on this one; only the pages under docs/ come whole, for the size's move check.
#[AsQueryHandler]
final readonly class WholeChangeAtHandler
{
    public function __construct(private PullRequestHeadFetch $fetch)
    {
    }

    public function __invoke(WholeChangeAt $query): WholeChange
    {
        return new LocalGitForge(LocalRepository::existingAt($query->source->repository, $query->source->base), new NameStatusParser(), fetch: $this->fetch)->changeWithWholeDocsAt($query->change, $query->head);
    }
}
