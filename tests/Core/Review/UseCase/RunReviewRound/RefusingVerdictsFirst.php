<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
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

// Refuses the first stores of a reviewer's end (a verdict unless a test names the failed or blocked event) in one of two ways, because the leases send only a lock back to the queue and retry any other refusal themselves.
final class RefusingVerdictsFirst implements Ledger
{
    public private(set) int $refused = 0;

    /**
     * @param Closure(): AppendResult $refusal
     */
    private function __construct(private readonly Ledger $inner, private readonly int $times, private readonly Closure $refusal, private readonly LedgerEventKind $kind)
    {
    }

    public static function refused(Ledger $inner, int $times, LedgerEventKind $kind = LedgerEventKind::VerdictReceived): self
    {
        return new self($inner, $times, static fn (): AppendResult => AppendResult::failed('the event was not stored: '.UniqueConstraintViolationException::class), $kind);
    }

    public static function lockedOut(Ledger $inner, int $times, LedgerEventKind $kind = LedgerEventKind::VerdictReceived): self
    {
        return new self($inner, $times, static fn (): AppendResult => AppendResult::lockedOut('the event was not stored: '.LockWaitTimeoutException::class), $kind);
    }

    #[Override]
    public function append(LedgerEvent $event): AppendResult
    {
        if ($this->kind === $event->kind && $this->refused < $this->times) {
            ++$this->refused;

            return ($this->refusal)();
        }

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
        return $this->inner->readOfKind($kind);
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
        return $this->inner->readOfKinds(...$kinds);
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
        return $this->inner->readOfKindsMentioning($texts, ...$kinds);
    }
}
