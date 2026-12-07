<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Infrastructure;

use Intakt\Plugin\GitHubForge\Contract\IssueHistory;

// The trusted histories one pick has read, kept for that pick only, because the urgent tasks' read after a failed read for every open task must not forget a body that read saw when a history cannot be read again.
final class HistoriesRead
{
    /** @var array<int, IssueHistory> */
    private array $histories = [];

    public function remember(int $pullRequest, IssueHistory $history): void
    {
        $this->histories[$pullRequest] = $history;
    }

    public function lastOf(int $pullRequest): ?IssueHistory
    {
        return $this->histories[$pullRequest] ?? null;
    }
}
