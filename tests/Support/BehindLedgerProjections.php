<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Doctrine\DBAL\DriverManager;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildState;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildTasks;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerProjection;
use Intakt\Core\Ledger\Contract\LedgerProjections;

// For a ledger kept in memory, which stores no row a projection could keep: every state is behind, so its readers take the rows from that ledger, as they do when a step commits after their catch-up.
final readonly class BehindLedgerProjections implements LedgerProjections
{
    // The board's build tasks read from the given ledger, in a database of their own, because a page test that replaces the ledger creates no schema and its board would otherwise catch up on tables a fresh database lacks (#5085).
    public static function buildTasksOver(Ledger $ledger): CurrentBuildTasks
    {
        $unused = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        return new CurrentBuildTasks($unused, new self(), new CurrentBuildState($unused), $ledger);
    }

    public function catchUp(LedgerProjection $projection): void
    {
    }

    public function isCaughtUp(LedgerProjection $projection): bool
    {
        return false;
    }
}
