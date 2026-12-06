<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Outage\Contract\OutageBegan;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\UuidV7;

#[CoversClass(WatcherLedger::class)]
final class OpenOutageTest extends TestCase
{
    public function testTheOutageStateReadsOnlyTheNewestRowOfEachOutageKind(): void
    {
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::exactly(2))->method('newestOfKindAbout')
            ->willReturnCallback(static fn (LedgerEventKind $kind, string $subject): ?RecordedEvent => LedgerEventKind::OutageBegan === $kind && OutageBegan::SUBJECT === $subject ? self::row($kind, '{}') : null);
        $ledger->expects(self::never())->method('readOfKindsMentioning');
        $ledger->expects(self::never())->method('readOfKind');
        $ledger->expects(self::never())->method('readInOrder');

        new WatcherLedger($ledger)->openOutage();
    }

    public function testNoOutageBegunIsNoOpenOutage(): void
    {
        self::assertNull(new WatcherLedger($this->ledgerWith(null, null))->openOutage());
    }

    public function testAnOutageBegunWithNoEndIsOpenAndNamedByItsRow(): void
    {
        $began = self::row(LedgerEventKind::OutageBegan, '{}');

        self::assertSame($began->id->toRfc4122(), new WatcherLedger($this->ledgerWith($began, null))->openOutage());
    }

    public function testAnOutageEndedThatNamesTheNewestBeganRowReadsAsOnline(): void
    {
        $began = self::row(LedgerEventKind::OutageBegan, '{}');
        $ended = self::row(LedgerEventKind::OutageEnded, json_encode(['ends' => $began->id->toRfc4122()], JSON_THROW_ON_ERROR));

        self::assertNull(new WatcherLedger($this->ledgerWith($began, $ended))->openOutage());
    }

    public function testAnOutageBegunAfterTheNewestEndReadsAsOfflineWhateverItsId(): void
    {
        $later = self::row(LedgerEventKind::OutageBegan, '{}');
        $ended = self::row(LedgerEventKind::OutageEnded, json_encode(['ends' => new UuidV7()->toRfc4122()], JSON_THROW_ON_ERROR));

        self::assertSame($later->id->toRfc4122(), new WatcherLedger($this->ledgerWith($later, $ended))->openOutage());
    }

    public function testAnEndThatNamesNoOutageLeavesTheNewestOutageOpen(): void
    {
        $began = self::row(LedgerEventKind::OutageBegan, '{}');

        self::assertSame($began->id->toRfc4122(), new WatcherLedger($this->ledgerWith($began, self::row(LedgerEventKind::OutageEnded, 'not json')))->openOutage());
    }

    public function testTheEndNamesTheOutageItClosesUnderTheSharedSubject(): void
    {
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::once())->method('append')
            ->with(self::callback(static fn (LedgerEvent $event): bool => OutageBegan::SUBJECT === $event->subject && 'began-row' === json_decode($event->payload, true)['ends']))
            ->willReturn(AppendResult::appended(new UuidV7()));

        new WatcherLedger($ledger)->outageEnded('began-row', new DateTimeImmutable('2026-12-06T10:00:00Z'));
    }

    private function ledgerWith(?RecordedEvent $began, ?RecordedEvent $ended): Ledger
    {
        $ledger = $this->createStub(Ledger::class);
        $ledger->method('newestOfKindAbout')->willReturnCallback(static fn (LedgerEventKind $kind): ?RecordedEvent => LedgerEventKind::OutageBegan === $kind ? $began : $ended);

        return $ledger;
    }

    private static function row(LedgerEventKind $kind, string $payload): RecordedEvent
    {
        return new RecordedEvent(new UuidV7(), new LedgerEvent($kind, $payload, OutageBegan::SUBJECT), new DateTimeImmutable('2026-12-06T10:00:00Z'));
    }
}
