<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\JudgeRound;

use Intakt\Core\Review\Contract\RecurringP1Found;
use Intakt\Core\Review\Contract\RecurringP1HandedOver;

final readonly class RecurringP1HandOvers
{
    /**
     * @param list<RecurringP1HandedOver>         $due
     * @param array<string, array<string, true>> $handedOverRounds
     */
    public function __construct(
        public array $due,
        // Each round on a head from the third on that flagged the key, by key, because none of them is reused or escalated again.
        private array $handedOverRounds,
    ) {
    }

    public function covers(RecurringP1Found $found): bool
    {
        return isset($this->handedOverRounds[$found->key][$found->round]);
    }
}
