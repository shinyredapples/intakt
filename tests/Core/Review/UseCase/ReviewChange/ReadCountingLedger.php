<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\ReviewChange;

use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Contract\Subjects;
use Override;
use Symfony\Component\Uid\Uuid;

// Counts every read and the rows it returned, so a test can tell whether a reader scans the ledger once per round or once per reviewer, and whether it fetched more than the round's own rows.
final class ReadCountingLedger implements Ledger
{
    public int $reads = 0;

    public int $rows = 0;

    public int $wholeKindReads = 0;

    public function __construct(private readonly Ledger $ledger)
    {
    }

    #[Override]
    public function append(LedgerEvent $event): AppendResult
    {
        return $this->ledger->append($event);
    }

    #[Override]
    public function readInOrder(): RecordedEvents
    {
        ++$this->wholeKindReads;

        return $this->counted($this->ledger->readInOrder());
    }

    #[Override]
    public function readOfKind(LedgerEventKind $kind): RecordedEvents
    {
        ++$this->wholeKindReads;

        return $this->counted($this->ledger->readOfKind($kind));
    }

    #[Override]
    public function readOfKindAbout(LedgerEventKind $kind, string $subject): RecordedEvents
    {
        return $this->counted($this->ledger->readOfKindAbout($kind, $subject));
    }

    #[Override]
    public function newestOfKindAbout(LedgerEventKind $kind, string $subject): ?RecordedEvent
    {
        ++$this->reads;

        return $this->ledger->newestOfKindAbout($kind, $subject);
    }

    #[Override]
    public function newestOfKind(LedgerEventKind $kind): ?RecordedEvent
    {
        ++$this->reads;

        return $this->ledger->newestOfKind($kind);
    }

    #[Override]
    public function readOfKindWithoutSubject(LedgerEventKind $kind): RecordedEvents
    {
        return $this->counted($this->ledger->readOfKindWithoutSubject($kind));
    }

    #[Override]
    public function readOfKinds(LedgerEventKind ...$kinds): RecordedEvents
    {
        ++$this->wholeKindReads;

        return $this->counted($this->ledger->readOfKinds(...$kinds));
    }

    #[Override]
    public function readOfKindsFrom(Uuid $first, Subjects $subjects, LedgerEventKind ...$kinds): RecordedEvents
    {
        return $this->counted($this->ledger->readOfKindsFrom($first, $subjects, ...$kinds));
    }

    #[Override]
    public function readOfKindAfter(LedgerEventKind $kind, ?Uuid $after, int $limit): RecordedEvents
    {
        return $this->counted($this->ledger->readOfKindAfter($kind, $after, $limit));
    }

    #[Override]
    public function readMentioning(Mentions $texts): RecordedEvents
    {
        return $this->counted($this->ledger->readMentioning($texts));
    }

    #[Override]
    public function readOfKindsMentioning(Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents
    {
        return $this->counted($this->ledger->readOfKindsMentioning($texts, ...$kinds));
    }

    private function counted(RecordedEvents $read): RecordedEvents
    {
        $events = iterator_to_array($read, false);
        ++$this->reads;
        $this->rows += count($events);

        return new RecordedEvents($events);
    }
}
