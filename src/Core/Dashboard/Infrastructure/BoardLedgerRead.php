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
        $ownTransaction = !$this->connection->isTransactionActive();

        // Before it begins, because MySQL and MariaDB set the level of the next transaction only and refuse to change a running one; a connection set to read committed would otherwise read each statement at its own moment.
        if ($ownTransaction && $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        return $this->connection->transactional(fn (): BoardLedgerMoment => $this->inOneSnapshot($ownTransaction));
    }

    // PostgreSQL reads each statement at its own moment by default and takes the level only as its transaction's first statement, so it asks here; SQLite keeps one snapshot per transaction. Only a transaction of its own may ask, because a nested one is a savepoint after its outer transaction's reads.
    private function inOneSnapshot(bool $ownTransaction): BoardLedgerMoment
    {
        if ($ownTransaction && $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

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
}
