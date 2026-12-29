<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ReleaseBuildSlot;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Platform\Contract\CommandMessage;

// Names the slot and the task both, because a release delivered again after the slot took its next task must not free that one.
final readonly class ReleaseBuildSlot implements CommandMessage
{
    public function __construct(
        public string $project,
        public int $slot,
        public int $task,
        public string $reason,
        // Null when no build ran at all, so the task is parked as one that could not start.
        public ?BuildEnd $end = null,
        // Null when the Maintainer releases whatever claim of the task holds the slot; a build's release names its own claim, because it can arrive after the slot claimed the same task again.
        public ?DateTimeImmutable $claimedAt = null,
    ) {
    }
}
