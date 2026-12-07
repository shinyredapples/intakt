<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// The running fresh builds that expiring room started past a project's limit, by project, because the room is the pool's and every project's such build spends it, while the project page names only its own.
final readonly class BuildsOnExpiringRoom
{
    /**
     * @param array<int|string, int> $byProject
     */
    public function __construct(
        private array $byProject = [],
    ) {
    }

    public function inThePool(): int
    {
        return array_sum($this->byProject);
    }

    public function runOneOf(string $project): bool
    {
        return ($this->byProject[$project] ?? 0) > 0;
    }
}
