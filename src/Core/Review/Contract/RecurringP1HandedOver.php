<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

final readonly class RecurringP1HandedOver
{
    /**
     * @param list<EarlierRound> $earlierRounds
     */
    public function __construct(
        public string $round,
        public string $finding,
        public string $key,
        // The first round on each earlier head that flagged the key, so the hand-over names the heads it came back on.
        public array $earlierRounds,
    ) {
    }
}
