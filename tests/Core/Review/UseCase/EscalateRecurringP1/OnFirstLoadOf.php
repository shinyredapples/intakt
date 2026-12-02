<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\EscalateRecurringP1;

use Closure;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Intakt\Core\Ledger\Domain\EventRecord;

// Runs the other work once, after the query that first loads an event naming the round, so the next query of the same read sees what it committed.
final class OnFirstLoadOf
{
    public private(set) bool $done = false;

    /**
     * @param Closure(): void $other
     */
    public function __construct(
        private readonly string $round,
        private readonly Closure $other,
    ) {
    }

    public function postLoad(PostLoadEventArgs $loaded): void
    {
        $record = $loaded->getObject();

        if (!$this->done && $record instanceof EventRecord && str_contains($record->payload(), $this->round)) {
            $this->done = true;
            ($this->other)();
        }
    }
}
