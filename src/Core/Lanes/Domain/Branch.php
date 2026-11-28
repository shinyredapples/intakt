<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Two tasks that rework one pull request share its branch, so the pull request names the branch when there is one; the prefix keeps an issue and a pull request of the same number apart.
final readonly class Branch
{
    private function __construct(
        public string $project,
        public string $name,
    ) {
    }

    public static function of(string $project, int $issue, ?int $pullRequest): self
    {
        return new self($project, null === $pullRequest ? 'issue/'.$issue : 'pull-request/'.$pullRequest);
    }
}
