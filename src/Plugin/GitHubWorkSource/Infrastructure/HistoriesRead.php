<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Infrastructure;

use Intakt\Plugin\GitHubForge\Contract\IssueHistory;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The trusted histories one read of a project's pull requests has seen, kept for that read only (one pick), because the urgent tasks' read after a failed read for every open task must not forget a body that read saw when a history cannot be read again.
#[Exclude]
final class HistoriesRead
{
    /** @var array<int, IssueHistory> */
    private array $histories = [];

    public function __construct(
        public readonly string $project,
    ) {
    }

    public function remember(int $pullRequest, IssueHistory $history): void
    {
        $this->histories[$pullRequest] = $history;
    }

    public function lastOf(int $pullRequest): ?IssueHistory
    {
        return $this->histories[$pullRequest] ?? null;
    }
}
