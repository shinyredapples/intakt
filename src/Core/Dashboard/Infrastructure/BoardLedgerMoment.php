<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\BuildTask;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The rows the board page places its cards and banners from and the build tasks it shows, read at one moment by BoardLedgerRead; excluded from the container because each read builds one.
#[Exclude]
final readonly class BoardLedgerMoment
{
    /**
     * @param list<BuildTask> $tasks
     */
    public function __construct(
        public RecordedEvents $events,
        public array $tasks,
    ) {
    }
}
