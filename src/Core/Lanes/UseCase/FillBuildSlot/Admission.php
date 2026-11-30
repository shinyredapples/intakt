<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Plugin\WorkSource\Contract\Task;

// The task a slot is about to claim, with the standing of the projects that competed for the slot when it was chosen.
final readonly class Admission
{
    public function __construct(
        public string $project,
        public Task $task,
        public ShareStanding $rivals,
    ) {
    }
}
