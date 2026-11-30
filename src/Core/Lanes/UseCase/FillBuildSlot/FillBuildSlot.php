<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Platform\Contract\CommandMessage;

// No project, because a free slot goes to whichever project the weekly shares put first.
final readonly class FillBuildSlot implements CommandMessage
{
    public function __construct(
        public int $slot,
    ) {
    }
}
