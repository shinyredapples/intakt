<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerProjection;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// Of a kind no projection of the app keeps, so the kernel's own projections never see its rows.
final class RecordingProjection implements LedgerProjection
{
    /** @var list<array{int, string}> */
    public array $applied = [];

    public int $forgotten = 0;

    public function kind(): LedgerEventKind
    {
        return LedgerEventKind::ReviewStarted;
    }

    public function apply(RecordedEvent $recorded, int $position): void
    {
        $this->applied[] = [$position, $recorded->event->payload];
    }

    public function forget(): void
    {
        $this->applied = [];
        ++$this->forgotten;
    }
}
