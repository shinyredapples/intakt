<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The pick travels with the tasks passed over to reach it, because a search that ends at urgent work already holds that pick, and asking the source again could find nothing on a read that fails.
#[Exclude]
final readonly class FirstPick
{
    public function __construct(
        public PassedOverTasks $passedOver,
        public ?Task $task,
    ) {
    }
}
