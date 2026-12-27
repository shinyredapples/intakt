<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\HandBudgetHeadToLanding;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\CommandMessage;

final readonly class HandBudgetHeadToLanding implements CommandMessage
{
    public function __construct(
        public string $roundId,
        public DateTimeImmutable $decidedAt,
    ) {
    }
}
