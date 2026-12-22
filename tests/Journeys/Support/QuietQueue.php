<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use Symfony\Component\Clock\ClockInterface;

// A journey opens its next round through this, because opening a round reads and then writes in one SQLite transaction, and SQLite refuses that write at once, without its busy timeout, while a worker still writes for the earlier round ("database is locked").
final readonly class QuietQueue
{
    private const float POLL_SECONDS = 0.2;

    // The consumer's state as a closure, because the failure text must tell it as it is at the end of the wait.
    /**
     * @param Closure(): string $consumerState
     */
    public function __construct(
        private InstanceDatabase $database,
        private ClockInterface $clock,
        private float $budgetSeconds,
        private Closure $consumerState,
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
        $from = $this->seconds();
        $until = $from + $this->budgetSeconds;

        while (!$this->database->holdsNoMessage()) {
            $left = $until - $this->seconds();

            if ($left <= 0.0) {
                $this->refuseWhileOccupied();

                break;
            }

            // Never past the deadline, because a full poll would otherwise open the round after the budget.
            $this->clock->sleep(min(self::POLL_SECONDS, $left));
        }

        $emptyAt = $this->seconds();

        // Checked again, because a real clock can still sleep past the deadline and an empty queue seen after it is no answer within the budget.
        if ($emptyAt > $until) {
            throw QueueStayedBusy::emptiedTooLate($this->budgetSeconds, $emptyAt - $from);
        }
    }

    private function seconds(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    // Returns when the count finds no row, because the queue then emptied since the last look and is late, not occupied.
    private function refuseWhileOccupied(): void
    {
        $rows = $this->database->rowsAt($this->clock->now());

        if (!$rows->areNone()) {
            throw QueueStayedBusy::stillOccupied($this->budgetSeconds, $rows, ($this->consumerState)());
        }
    }
}
