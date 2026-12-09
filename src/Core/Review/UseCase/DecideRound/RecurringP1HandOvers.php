<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\DecideRound;

use Intakt\Core\Review\Contract\RecurringP1Found;
use Intakt\Core\Review\Contract\RecurringP1HandedOver;

final readonly class RecurringP1HandOvers
{
    /**
     * @param list<RecurringP1HandedOver> $due
     * @param array<string, true>         $handedOverRounds
     */
    public function __construct(
        public array $due,
        // Each round on a head handed over for any key, because none of its recurrences is reused or escalated.
        private array $handedOverRounds,
    ) {
    }

    public function covers(RecurringP1Found $found): bool
    {
        return isset($this->handedOverRounds[$found->round]);
    }
}
