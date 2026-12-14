<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Domain\ProjectionPosition;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedgerProjections;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(DoctrineLedgerProjections::class)]
#[CoversClass(ProjectionPosition::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
final class DoctrineLedgerProjectionsOnSqliteTest extends KernelTestCase
{
    private Connection $connection;

    private DoctrineLedger $ledger;

    private DoctrineLedgerProjections $projections;

    private RecordingProjection $projection;

    public function testACatchUpAppliesTheRowsOfItsKindInLedgerOrder(): void
    {
        $first = $this->append(LedgerEventKind::ReviewStarted, 'first');
        $this->append(LedgerEventKind::JudgeDone, 'other kind');
        $second = $this->append(LedgerEventKind::ReviewStarted, 'second');

        $this->projections->catchUp($this->projection);

        self::assertSame([[$first, '"first"'], [$second, '"second"']], $this->projection->applied);
        self::assertSame($second, $this->appliedPosition());
    }

    public function testASecondCatchUpAppliesOnlyTheRowsStoredSinceTheFirst(): void
    {
        $this->append(LedgerEventKind::ReviewStarted, 'first');
        $this->projections->catchUp($this->projection);
        $second = $this->append(LedgerEventKind::ReviewStarted, 'second');
        $this->projection->applied = [];

        $this->projections->catchUp($this->projection);

        self::assertSame([[$second, '"second"']], $this->projection->applied);
        self::assertSame(1, $this->projection->forgotten);
    }

    public function testACatchUpThatFindsNothingNewAppliesAndForgetsNothing(): void
    {
        $this->append(LedgerEventKind::ReviewStarted, 'first');
        $this->projections->catchUp($this->projection);
        $this->projection->applied = [];

        $this->projections->catchUp($this->projection);

        self::assertSame([], $this->projection->applied);
        self::assertSame(1, $this->projection->forgotten);
    }

    public function testAProjectionWithoutAnyRowOfItsKindWritesNoPosition(): void
    {
        $this->append(LedgerEventKind::JudgeDone, 'other kind');

        $this->projections->catchUp($this->projection);

        self::assertNull($this->appliedPosition());
        self::assertSame(0, $this->projection->forgotten);
    }

    public function testARowStoredBelowTheAppliedOnesAppliesEveryRowAgain(): void
    {
        $first = $this->append(LedgerEventKind::ReviewStarted, 'first');
        $second = $this->append(LedgerEventKind::ReviewStarted, 'second');
        $this->projections->catchUp($this->projection);

        $this->connection->transactional(function () use ($first): void {
            $this->projections->catchUpWith($this->projection, $first);
        });

        self::assertSame([[$first, '"first"'], [$second, '"second"']], $this->projection->applied);
        self::assertSame(2, $this->projection->forgotten);
    }

    public function testALedgerThatLostRowsAppliesTheRemainingRowsAgain(): void
    {
        $this->append(LedgerEventKind::ReviewStarted, 'first');
        $this->projections->catchUp($this->projection);
        $this->connection->update(ProjectionPosition::TABLE, ['position' => 1000], ['name' => RecordingProjection::class]);

        $this->projections->catchUp($this->projection);

        self::assertCount(1, $this->projection->applied);
        self::assertSame(2, $this->projection->forgotten);
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $connection = $registry->getConnection();
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->ledger = new DoctrineLedger($registry, new MockClock('2026-12-14 08:00:00'));
        $this->projections = new DoctrineLedgerProjections($connection);
        $this->projection = new RecordingProjection();
    }

    private function append(LedgerEventKind $kind, string $payload): int
    {
        self::assertTrue($this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
        $position = $this->connection->fetchOne('SELECT MAX(position) FROM ledger_event');
        self::assertIsNumeric($position);

        return (int) $position;
    }

    private function appliedPosition(): ?int
    {
        $position = $this->connection->fetchOne('SELECT position FROM '.ProjectionPosition::TABLE.' WHERE name = ?', [RecordingProjection::class]);

        return is_numeric($position) ? (int) $position : null;
    }
}
