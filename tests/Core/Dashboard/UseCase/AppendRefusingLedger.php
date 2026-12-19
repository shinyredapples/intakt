<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Contract\Subjects;
use Symfony\Component\Uid\Uuid;

final readonly class AppendRefusingLedger implements Ledger
{
    public function __construct(private Ledger $reads)
    {
    }

    public function append(LedgerEvent $event): AppendResult
    {
        return AppendResult::failed('disk full');
    }

    public function readInOrder(): RecordedEvents
    {
        return $this->reads->readInOrder();
    }

    public function readOfKind(LedgerEventKind $kind): RecordedEvents
    {
        return $this->reads->readOfKind($kind);
    }

    public function readOfKindAbout(LedgerEventKind $kind, string $subject): RecordedEvents
    {
        return $this->reads->readOfKindAbout($kind, $subject);
    }

    public function newestOfKindAbout(LedgerEventKind $kind, string $subject): ?RecordedEvent
    {
        return $this->reads->newestOfKindAbout($kind, $subject);
    }

    public function newestOfKind(LedgerEventKind $kind): ?RecordedEvent
    {
        return $this->reads->newestOfKind($kind);
    }

    public function readOfKindWithoutSubject(LedgerEventKind $kind): RecordedEvents
    {
        return $this->reads->readOfKindWithoutSubject($kind);
    }

    public function readOfKinds(LedgerEventKind ...$kinds): RecordedEvents
    {
        return $this->reads->readOfKinds(...$kinds);
    }

    public function readOfKindsFrom(Uuid $first, Subjects $subjects, LedgerEventKind ...$kinds): RecordedEvents
    {
        return $this->reads->readOfKindsFrom($first, $subjects, ...$kinds);
    }

    public function readOfKindAfter(LedgerEventKind $kind, ?Uuid $after, int $limit): RecordedEvents
    {
        return $this->reads->readOfKindAfter($kind, $after, $limit);
    }

    public function readMentioning(Mentions $texts): RecordedEvents
    {
        return $this->reads->readMentioning($texts);
    }

    public function readOfKindsMentioning(Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents
    {
        return $this->reads->readOfKindsMentioning($texts, ...$kinds);
    }
}
