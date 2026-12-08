<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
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

    #[Override]
    public function count(): int
    {
        $occupied = $this->connection->fetchOne('SELECT COUNT(*) FROM build_slot WHERE task IS NOT NULL');

        return is_numeric($occupied) ? (int) $occupied : 0;
    }
}
