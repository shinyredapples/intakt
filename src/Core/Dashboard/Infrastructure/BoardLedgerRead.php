<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;

// The board page's ledger rows and build tasks at one moment, so the cards, the banners and Working now never show the install at two moments (decision 2 of #5085).
final readonly class BoardLedgerRead
{
    public function __construct(
        private Connection $connection,
        private Ledger $ledger,
        private CurrentBuildTasks $buildTasks,
    ) {
    }

    // Caught up before the transaction, because catching up writes; both reads then run in one transaction, whose snapshot holds them at one moment, and it ends before the board is rendered or its cards priced.
    public function now(): BoardLedgerMoment
    {
        $this->buildTasks->catchUp();

        // A nested transaction is a savepoint after its outer transaction's reads, so it keeps that transaction's level and asks for none.
        if ($this->connection->isTransactionActive()) {
            return $this->connection->transactional($this->read(...));
        }

        return $this->inOneSnapshot();
    }

    private function read(): BoardLedgerMoment
    {
        return new BoardLedgerMoment($this->ledger->readOfKinds(...$this->kindsBesideTheBuild()), $this->buildTasks->current());
    }

    // Every kind but the build steps, because the cards and banners read none and the build tasks come from the kept state, so old build history does not grow the board's read; derived from the kinds, so a new kind reaches the banners without a second list.
    /**
     * @return list<LedgerEventKind>
     */
    private function kindsBesideTheBuild(): array
    {
        return array_values(array_filter(LedgerEventKind::cases(), static fn (LedgerEventKind $kind): bool => LedgerEventKind::BuildStepEnded !== $kind));
    }

    // MySQL and MariaDB set the level of the next transaction only and refuse to change a running one, so they ask before it begins; PostgreSQL takes it only as the transaction's first statement. Both may run a connection at read committed, which reads each statement at its own moment; SQLite keeps one snapshot per transaction.
    private function inOneSnapshot(): BoardLedgerMoment
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        return $this->connection->transactional(function () use ($platform): BoardLedgerMoment {
            if ($platform instanceof PostgreSQLPlatform) {
                $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            return $this->read();
        });
    }
}
