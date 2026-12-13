<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Doctrine\DBAL\Connection;
use Intakt\Core\Review\Contract\ChangeAddress;

// Read from the listing's own table with one statement, because a pull request's head moves at the listing, before any CI line names the new head (a green head waiting for lane capacity may get none for long), and an entity the watcher detached could hold a head the next listing replaced.
final readonly class ListedHeads
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    // Null for a pull request no listing holds, because then nothing tells the head moved.
    public function headOf(string $project, string $change): ?string
    {
        /** @var list<array{change_ref: string, head: string}> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT change_ref, head FROM watcher_seen_change WHERE project = ?', [$project]);

        return array_find($rows, static fn (array $row): bool => ChangeAddress::sameChange($row['change_ref'], $change))['head'] ?? null;
    }
}
