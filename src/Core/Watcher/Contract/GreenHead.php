<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use DateTimeImmutable;

final readonly class GreenHead
{
    public function __construct(
        public string $project,
        public string $change,
        public string $head,
        public DateTimeImmutable $greenSince,
        // Null while no live round was started for this exact head.
        public ?string $roundId,
    ) {
    }
}
