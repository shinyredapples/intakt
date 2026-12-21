<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Watcher\Contract\FailingMains;
use LogicException;

// The board page's ledger rows and build tasks at one moment, so the cards, the banners and Working now never show the install at two moments (decision 2 of #5085).
final readonly class BoardLedgerRead
{
    public function __construct(
        private Connection $connection,
        private Ledger $ledger,
        private CurrentBuildTasks $buildTasks,
    ) {
    }

    public function now(): BoardLedgerMoment
    {
        return $this->placedNow(static fn (BoardLedgerMoment $moment): BoardLedgerMoment => $moment);
    }

    // Caught up before the transaction, because catching up writes; both reads and the placement then run in one transaction, whose snapshot holds them at one moment, because placing a card reads its published status and the watcher's red heads, which a commit between the read and the placement could move to another column than the banners show (decision 2 of #5085). It ends before the board is rendered or its cards priced.
    /**
     * @template T
     *
     * @param Closure(BoardLedgerMoment): T $place
     *
     * @return T
     */
    public function placedNow(Closure $place): mixed
    {
        $this->buildTasks->catchUp();

        return $this->atOneMoment(fn (): mixed => $place($this->read()));
    }

    // Every read the closure makes sees one state of the ledger, as the board's own read does, so a reader that reads by several kinds or page by page never mixes two moments.
    /**
     * @template T
     *
     * @param Closure(): T $read
     *
     * @return T
     */
    public function atOneMoment(Closure $read): mixed
    {
        if ($this->connection->isTransactionActive()) {
            return $this->connection->transactional(fn (): mixed => $this->insideAnOpenTransaction($read));
        }

        return $this->inOneSnapshot($read);
    }

    private function read(): BoardLedgerMoment
    {
        return new BoardLedgerMoment($this->ledger->readOfKinds(...$this->kindsTheBoardPlaces()), $this->buildTasks->current());
    }

    // Only the rows that place the cards, the lines the banners decide on and the check durations the status line shows, never the reviewer and usage rows that are most of a busy ledger, because only the shown cards read those, after the snapshot (#5268); taken from the lists their readers keep, so a kind added to one reaches this read without a second list.
    /**
     * @return list<LedgerEventKind>
     */
    private function kindsTheBoardPlaces(): array
    {
        $kinds = [];

        foreach ([...BoardCardRows::PLACING, ...WatcherLines::ALL, ...FailingMains::KINDS, ...LedgerReviewPages::CHECK_DURATIONS] as $kind) {
            $kinds[$kind->value] = $kind;
        }

        return array_values($kinds);
    }

    // A nested transaction is a savepoint, which keeps its outer transaction's level and can ask for none: SQLite keeps one snapshot per transaction, but another engine's outer transaction may run at read committed, where each read sees its own moment, so the board refuses it instead of mixing two moments.
    /**
     * @template T
     *
     * @param Closure(): T $read
     *
     * @return T
     */
    private function insideAnOpenTransaction(Closure $read): mixed
    {
        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            throw new LogicException('The board reads the ledger in a transaction of its own, because it cannot set the isolation level of a transaction it did not open.');
        }

        return $read();
    }

    // MySQL and MariaDB set the level of the next transaction only and refuse to change a running one, so they ask before it begins; PostgreSQL takes it only as the transaction's first statement. Both may run a connection at read committed, which reads each statement at its own moment; SQLite keeps one snapshot per transaction.
    /**
     * @template T
     *
     * @param Closure(): T $read
     *
     * @return T
     */
    private function inOneSnapshot(Closure $read): mixed
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        return $this->connection->transactional(function () use ($platform, $read): mixed {
            if ($platform instanceof PostgreSQLPlatform) {
                $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            return $read();
        });
    }
}
