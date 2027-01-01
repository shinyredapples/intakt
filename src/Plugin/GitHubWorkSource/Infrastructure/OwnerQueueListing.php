<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Infrastructure;

use Intakt\Plugin\GitHubWorkSource\Domain\IntakePlan;
use Intakt\Plugin\WorkSource\Contract\OwnerQueueTasks;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class OwnerQueueListing implements OwnerQueueTasks
{
    /** @var array<string, ?IntakePlan> */
    private array $plans = [];

    public function __construct(private readonly CompleteListing $listing)
    {
    }

    public function priorityOf(string $project, int $number): ?TaskPriority
    {
        return $this->planOf($project)?->listed($number)?->priority()->asTaskPriority();
    }

    public function hasEnded(string $project, int $number): bool
    {
        return $this->planOf($project)?->hasEnded($number) ?? false;
    }

    // Remember a short listing too, because a second read could give only the later tasks new priorities.
    private function planOf(string $project): ?IntakePlan
    {
        if (!array_key_exists($project, $this->plans)) {
            $this->plans[$project] = $this->listing->planOf($project);
        }

        return $this->plans[$project];
    }
}
