<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Platform\Contract\CommandMessage;

final readonly class FillBuildSlot implements CommandMessage
{
    public function __construct(
        public string $project,
        public int $slot,
    ) {
    }
}
