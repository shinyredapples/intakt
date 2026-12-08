<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Lanes\Contract\ActiveBuilds;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(ActiveBuilds::class)]
final readonly class OccupiedBuildSlots implements ActiveBuilds
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    // Counted holding slot 1's row, the admission lock every claim takes before it reads the holds, so a claim that read them before a drain committed is waited for and counted, never missed while still open. A write and not FOR UPDATE, because SQLite has no row lock and only a write waits there for an open claim.
    #[Override]
    public function count(): int
    {
        return $this->connection->transactional(static function (Connection $connection): int {
            $connection->executeStatement('UPDATE build_slot SET number = number WHERE number = ?', [BuildSlots::ADMISSION_SLOT], [Types::BIGINT]);
            $occupied = $connection->fetchOne('SELECT COUNT(*) FROM build_slot WHERE task IS NOT NULL');

            return is_numeric($occupied) ? (int) $occupied : 0;
        });
    }
}
