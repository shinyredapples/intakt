<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Plugin\WorkSource\Contract\Task;

// The rivals travel with the pick, because the claim checks the standing again among the same projects the pick was chosen from.
final readonly class Admission
{
    public function __construct(
        public string $project,
        public Task $task,
        public ShareStanding $rivals,
    ) {
    }
}
