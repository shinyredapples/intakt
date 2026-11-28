<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use Closure;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception as DbalException;
use Intakt\Core\Ledger\Contract\LedgerEventAppended;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

// Holds an event appended inside a transaction until the outermost commit, because its row is not stored before then. Which held rows a savepoint rollback took back is not followed: the ledger is asked right before the commit, so a row the database discarded, however the statement was written, is never announced.
final class LedgerAnnouncements implements ResetInterface
{
    /** @var list<LedgerEventAppended> */
    private array $held = [];

    private bool $inTransaction = false;

    public function __construct(
        private readonly EventDispatcherInterface $events,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function announce(LedgerEventAppended $appended): void
    {
        if (!$this->inTransaction) {
            $this->events->dispatch($appended);

            return;
        }

        $this->held[] = $appended;
    }

    public function transactionBegan(): void
    {
        $this->held = [];
        $this->inTransaction = true;
    }

    /**
     * @param Closure(list<Uuid>): list<string> $storedInLedgerOrder the RFC 4122 ids of the given events that the ledger stores, in ledger order
     */
    // Run inside the transaction, right before the driver commit, so the read sees every savepoint rollback. A failed read keeps none: a row missing from an open page comes back with a reload, while one announced but discarded would stay there.
    public function keepOnlyStored(Closure $storedInLedgerOrder): void
    {
        if ([] === $this->held) {
            return;
        }

        $byId = [];
        foreach ($this->held as $appended) {
            $byId[$appended->recorded->id->toRfc4122()] = $appended;
        }

        try {
            $stored = $storedInLedgerOrder(array_values(array_map(static fn (LedgerEventAppended $appended): Uuid => $appended->recorded->id, $byId)));
        } catch (DriverException|DbalException $failure) {
            $this->held = [];
            $this->logger->warning('The stored ledger events could not be read before the commit, so none of them was announced.', ['exception' => $failure]);

            return;
        }

        $this->held = array_values(array_filter(array_map(static fn (string $id): ?LedgerEventAppended => $byId[$id] ?? null, $stored)));
    }

    public function committed(): void
    {
        $held = $this->held;
        $this->reset();

        foreach ($held as $appended) {
            $this->events->dispatch($appended);
        }
    }

    public function rolledBack(): void
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->held = [];
        $this->inTransaction = false;
    }
}
