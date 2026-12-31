<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\LimitOwnerWaits;

use Closure;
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

// Runs the other work once, right after the first read that can hold one kind, because a line another worker appends without the reader's lock then lands between two reads of one count.
final class AfterFirstReadOf implements Ledger
{
    private bool $ran = false;

    /**
     * @param Closure(): void $other
     */
    public function __construct(
        private readonly Ledger $inner,
        private readonly LedgerEventKind $kind,
        private readonly Closure $other,
    ) {
    }

    #[Override]
    public function append(LedgerEvent $event): AppendResult
    {
        return $this->inner->append($event);
    }

    #[Override]
    public function readInOrder(): RecordedEvents
    {
        return $this->inner->readInOrder();
    }

    #[Override]
    public function readOfKind(LedgerEventKind $kind): RecordedEvents
    {
        return $this->afterwards($this->inner->readOfKind($kind), $kind);
    }

    #[Override]
    public function readOfKindAbout(LedgerEventKind $kind, string $subject): RecordedEvents
    {
        return $this->inner->readOfKindAbout($kind, $subject);
    }

    #[Override]
    public function newestOfKindAbout(LedgerEventKind $kind, string $subject): ?RecordedEvent
    {
        return $this->inner->newestOfKindAbout($kind, $subject);
    }

    #[Override]
    public function newestOfKind(LedgerEventKind $kind): ?RecordedEvent
    {
        return $this->inner->newestOfKind($kind);
    }

    #[Override]
    public function readOfKindWithoutSubject(LedgerEventKind $kind): RecordedEvents
    {
        return $this->inner->readOfKindWithoutSubject($kind);
    }

    #[Override]
    public function readOfKinds(LedgerEventKind ...$kinds): RecordedEvents
    {
        return $this->afterwards($this->inner->readOfKinds(...$kinds), ...$kinds);
    }

    #[Override]
    public function readOfKindsFrom(Uuid $first, Subjects $subjects, LedgerEventKind ...$kinds): RecordedEvents
    {
        return $this->inner->readOfKindsFrom($first, $subjects, ...$kinds);
    }

    #[Override]
    public function readOfKindAfter(LedgerEventKind $kind, ?Uuid $after, int $limit): RecordedEvents
    {
        return $this->inner->readOfKindAfter($kind, $after, $limit);
    }

    #[Override]
    public function readMentioning(Mentions $texts): RecordedEvents
    {
        return $this->inner->readMentioning($texts);
    }

    #[Override]
    public function readOfKindsMentioning(Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents
    {
        return $this->afterwards($this->inner->readOfKindsMentioning($texts, ...$kinds), ...$kinds);
    }

    private function afterwards(RecordedEvents $read, LedgerEventKind ...$kinds): RecordedEvents
    {
        if (!$this->ran && in_array($this->kind, $kinds, true)) {
            $this->ran = true;
            ($this->other)();
        }

        return $read;
    }
}
