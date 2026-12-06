<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use Symfony\Component\Clock\ClockInterface;

// A journey opens its next round through this, because opening a round reads and then writes in one SQLite transaction, and SQLite refuses that write at once, without its busy timeout, while a worker still writes for the earlier round ("database is locked").
final readonly class QuietQueue
{
    private const float POLL_SECONDS = 0.2;

    public function __construct(
        private InstanceDatabase $database,
        private ClockInterface $clock,
        private float $budgetSeconds,
    ) {
    }

    /**
     * @template T
     *
     * @param Closure(): T $open
     *
     * @return T
     */
    public function opened(Closure $open): mixed
    {
        $this->waitUntilNoMessageIsLeft();

        return $open();
    }

    private function waitUntilNoMessageIsLeft(): void
    {
        $until = $this->seconds() + $this->budgetSeconds;

        while (!$this->database->holdsNoMessage()) {
            $left = $until - $this->seconds();

            if ($left <= 0.0) {
                throw new QueueStayedBusy($this->budgetSeconds);
            }

            // Never past the deadline, because a full poll would otherwise open the round after the budget.
            $this->clock->sleep(min(self::POLL_SECONDS, $left));
        }

        // Checked again, because a real clock can still sleep past the deadline and an empty queue seen after it is no answer within the budget.
        if ($this->seconds() > $until) {
            throw new QueueStayedBusy($this->budgetSeconds);
        }
    }

    private function seconds(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
