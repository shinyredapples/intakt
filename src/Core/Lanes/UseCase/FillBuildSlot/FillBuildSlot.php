<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Domain\LaneProject;
use Intakt\Core\Platform\Contract\CommandMessage;

final readonly class FillBuildSlot implements CommandMessage
{
    public function __construct(
        public int $slot,
        public LaneProject $lane,
    ) {
    }
}
