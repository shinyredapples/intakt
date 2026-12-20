<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use Intakt\Core\Platform\Contract\CommandMessage;

// Redelivery must never act on a later turn of the same head.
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
