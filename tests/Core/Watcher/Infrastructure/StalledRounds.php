<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Infrastructure;

use Intakt\Core\Review\Contract\RoundStalls;

// Stalls exactly the rounds a test names, because the watcher's tests start rounds under ids that carry no start time.
final class StalledRounds implements RoundStalls
{
    /** @var array<string, true> */
    private array $stalled = [];

    public function stall(string $roundId): void
    {
        $this->stalled[$roundId] = true;
    }

    public function pastItsWaitCeiling(string $roundId): bool
    {
        return isset($this->stalled[$roundId]);
    }
}
