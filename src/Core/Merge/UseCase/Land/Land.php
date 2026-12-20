<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use Intakt\Core\Platform\Contract\CommandMessage;

// Names the take of the slot it was queued for, because a landing job handed out again after its head gave the slot back and took it again must not land, or give back, that later take.
final readonly class Land implements CommandMessage
{
    public function __construct(
        public string $project,
        public string $change,
        public string $head,
        public int $turn,
    ) {
    }
}
