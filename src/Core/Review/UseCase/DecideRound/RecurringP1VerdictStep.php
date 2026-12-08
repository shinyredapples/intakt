<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\DecideRound;

use Intakt\Core\Review\Contract\RecurringP1Found;

final readonly class RecurringP1VerdictStep
{
    /**
     * @param list<RecurringP1Found> $found
     */
    public function __construct(
        public array $found,
        public RecurringP1HandOvers $handOvers,
    ) {
    }
}
