<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use Intakt\Core\Ledger\Contract\LedgerEventAppended;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

// Holds an event appended inside a transaction until the outermost commit, per savepoint, because its row is not stored before then and a rollback to a savepoint takes back only the rows written since it.
final class LedgerAnnouncements implements ResetInterface
{
    /** @var list<LedgerEventAppended> */
    private array $held = [];

    /** @var list<array{name: string, held: list<LedgerEventAppended>}> */
    private array $savepoints = [];

    private bool $inTransaction = false;

    public function __construct(private readonly EventDispatcherInterface $events)
    {
    }

    public function announce(LedgerEventAppended $appended): void
    {
        if (!$this->inTransaction) {
            $this->events->dispatch($appended);

            return;
        }

        $last = array_key_last($this->savepoints);
        if (null === $last) {
            $this->held[] = $appended;

            return;
        }

        $this->savepoints[$last]['held'][] = $appended;
    }

    public function transactionBegan(): void
    {
        $this->inTransaction = true;
    }

    public function savepointCreated(string $name): void
    {
        if ($this->inTransaction) {
            $this->savepoints[] = ['name' => $name, 'held' => []];
        }
    }

    // Released events belong to the enclosing level from now on, so a rollback there still takes them back.
    public function savepointReleased(string $name): void
    {
        $at = $this->savepointNamed($name);
        if (null === $at) {
            $this->savepointStatementUnread();

            return;
        }

        $released = array_merge(...array_column(array_slice($this->savepoints, $at), 'held'));
        $this->savepoints = array_slice($this->savepoints, 0, $at);
        $enclosing = array_key_last($this->savepoints);
        if (null === $enclosing) {
            $this->held = [...$this->held, ...$released];

            return;
        }

        $this->savepoints[$enclosing]['held'] = [...$this->savepoints[$enclosing]['held'], ...$released];
    }

    // The savepoint itself stays, as the database keeps it after a rollback to it, so a later rollback to the same name still finds it.
    public function rolledBackTo(string $name): void
    {
        $at = $this->savepointNamed($name);
        if (null === $at) {
            $this->savepointStatementUnread();

            return;
        }

        $this->savepoints = array_slice($this->savepoints, 0, $at + 1);
        $this->savepoints[$at]['held'] = [];
    }

    // Drops every held event but keeps the savepoints, because which rows the statement took back is unknown: a missing row comes back with a reload, while one announced but never stored would stay on the page.
    public function savepointStatementUnread(): void
    {
        $this->held = [];
        foreach (array_keys($this->savepoints) as $at) {
            $this->savepoints[$at]['held'] = [];
        }
    }

    public function committed(): void
    {
        $held = array_merge($this->held, ...array_column($this->savepoints, 'held'));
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
        $this->savepoints = [];
        $this->inTransaction = false;
    }

    // SQLite compares savepoint names ignoring case, PostgreSQL compares a quoted one exactly, so of the savepoint each would take, the outer one is used: a rollback then drops at least the events whose rows the database took back.
    private function savepointNamed(string $name): ?int
    {
        $exactly = $this->newestSavepointWhere(static fn (string $saved): bool => $saved === $name);
        $ignoringCase = $this->newestSavepointWhere(static fn (string $saved): bool => 0 === strcasecmp($saved, $name));

        return null === $exactly ? $ignoringCase : min($exactly, $ignoringCase ?? $exactly);
    }

    /**
     * @param callable(string): bool $matches
     */
    // The newest one, because a database reuses a savepoint name by stacking a new savepoint over the older one.
    private function newestSavepointWhere(callable $matches): ?int
    {
        for ($at = array_key_last($this->savepoints); null !== $at && $at >= 0; --$at) {
            if ($matches($this->savepoints[$at]['name'])) {
                return $at;
            }
        }

        return null;
    }
}
