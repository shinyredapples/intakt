<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use Intakt\Core\Platform\Contract\CommandMessage;

// Names the change and the head both, because a landing job handed out again after the slot moved on must not land the next holder.
final readonly class Land implements CommandMessage
{
    public function __construct(
        public string $project,
        public string $change,
        public string $head,
    ) {
    }
}
