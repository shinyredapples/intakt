<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\JudgeRound;

use Intakt\Core\Review\Contract\RecurringP1Found;

final readonly class RecurringP1Judging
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
