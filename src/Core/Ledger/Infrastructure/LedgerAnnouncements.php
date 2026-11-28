<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\LedgerEventAppended;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

// Holds an event appended inside a transaction until the outermost commit, because only then is it known which rows survived; the savepoints in between are left to the database to judge.
final class LedgerAnnouncements implements ResetInterface
{
    private const string CHECK_SAVEPOINT = 'intakt_ledger_commit_check';

    /** @var array<string, LedgerEventAppended> */
    private array $held = [];

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly EventDispatcherInterface $events,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function announce(LedgerEventAppended $appended): void
    {
        if (!$this->connection()->isTransactionActive()) {
            $this->dispatch($appended);

            return;
        }

        $this->held[$appended->recorded->id->toRfc4122()] = $appended;
    }

    // Called inside the transaction right before the driver commit, because the rows then reflect every savepoint rollback however it was written.
    /**
     * @return list<LedgerEventAppended>
     *
     * @throws FailedCommitCheckMustBeUndone
     */
    public function storedOfHeld(): array
    {
        $held = $this->held;
        $this->held = [];

        if ([] === $held) {
            return [];
        }

        return $this->stillStored($held);
    }

    /**
     * @param list<LedgerEventAppended> $stored
     */
    public function announceCommitted(array $stored): void
    {
        foreach ($stored as $appended) {
            $this->dispatch($appended);
        }
    }

    public function dropHeld(): void
    {
        $this->held = [];
    }

    public function reset(): void
    {
        $this->dropHeld();
    }

    private function connection(): Connection
    {
        $connection = $this->registry->getConnection();
        assert($connection instanceof Connection);

        return $connection;
    }

    // The row is stored by now, so a listener's failure must not reach the caller as a failed append or commit, which a retry would turn into a second copy.
    private function dispatch(LedgerEventAppended $appended): void
    {
        try {
            $this->events->dispatch($appended);
            // Boundary: a stored event, which a failing listener must not report as unstored.
        } catch (Throwable $failure) {
            $this->report('A listener failed on the stored ledger event {id}; the event stays stored.', ['id' => $appended->recorded->id->toRfc4122(), 'exception' => $failure]);
        }
    }

    /**
     * @param array<string, LedgerEventAppended> $held
     *
     * @return list<LedgerEventAppended>
     *
     * @throws FailedCommitCheckMustBeUndone
     */
    private function stillStored(array $held): array
    {
        try {
            $ids = $this->storedIdsInLedgerOrder($held);
        } catch (Exception $failure) {
            // A live row a failed read leaves out is shown on reload, but a row the database discarded must never be pushed.
            $this->report('The ledger could not read which held events are stored, so none of the {count} is announced.', ['count' => count($held), 'exception' => $failure]);

            return [];
        }

        return array_values(array_map(static fn (string $id): LedgerEventAppended => $held[$id], array_filter($ids, static fn (string $id): bool => isset($held[$id]))));
    }

    /**
     * @param array<string, LedgerEventAppended> $held
     *
     * @return list<string>
     *
     * @throws Exception
     * @throws FailedCommitCheckMustBeUndone
     */
    private function storedIdsInLedgerOrder(array $held): array
    {
        $connection = $this->connection();
        $ids = array_map(static fn (LedgerEventAppended $appended) => $appended->recorded->id, array_values($held));
        $sql = 'SELECT id FROM ledger_event WHERE id IN ('.implode(', ', array_fill(0, count($ids), '?')).') ORDER BY position';
        $connection->createSavepoint(self::CHECK_SAVEPOINT);

        // A refused release aborts a PostgreSQL transaction just as a failed read does, so both are undone the same way.
        try {
            $stored = $connection->executeQuery($sql, $ids, array_fill(0, count($ids), UuidType::NAME))->fetchFirstColumn();
            $connection->releaseSavepoint(self::CHECK_SAVEPOINT);
        } catch (Exception $failure) {
            $this->undoTheCheck($connection);

            throw $failure;
        }

        return array_map(static fn (mixed $id): string => self::rfc4122Of($connection->convertToPHPValue($id, UuidType::NAME)), $stored);
    }

    // PostgreSQL aborts the whole transaction on a failed statement and then turns the commit into a rollback, so only rolling back to the savepoint lets the transaction's own writes commit; when that fails too, the commit must fail instead of reporting success for writes that are gone.
    /**
     * @throws FailedCommitCheckMustBeUndone
     */
    private function undoTheCheck(Connection $connection): void
    {
        try {
            $connection->rollbackSavepoint(self::CHECK_SAVEPOINT);
        } catch (Exception $failure) {
            throw FailedCommitCheckMustBeUndone::butTheRollbackToItsSavepointFailed(self::CHECK_SAVEPOINT, $failure);
        }
    }

    // A logger that fails must not turn a stored row into a failed append or commit either, so its failure goes to PHP's own error log, the one place left; only its class is written there, because its message can carry text the logger would have redacted.
    /**
     * @param array<string, mixed> $context
     */
    private function report(string $message, array $context): void
    {
        try {
            $this->logger->error($message, $context);
            // Boundary: the report of a failure that is already handled, which a failing logger must not undo.
        } catch (Throwable $failure) {
            error_log("The ledger's logger failed (".get_debug_type($failure).") while reporting: {$message}");
        }
    }

    private static function rfc4122Of(mixed $id): string
    {
        return $id instanceof Uuid ? $id->toRfc4122() : '';
    }
}
