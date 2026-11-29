<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ReleaseBuildSlot;

use Intakt\Core\Platform\Contract\CommandMessage;

// Names the slot and the task both, because a release delivered again after the slot took its next task must not free that one.
final readonly class ReleaseBuildSlot implements CommandMessage
{
    public function __construct(
        public string $project,
        public int $slot,
        public int $task,
        public string $reason,
    ) {
    }
}
