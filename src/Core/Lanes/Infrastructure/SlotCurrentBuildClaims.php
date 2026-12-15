<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(CurrentBuildClaims::class)]
final readonly class SlotCurrentBuildClaims implements CurrentBuildClaims
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    // Under the admission lock, because on a row-locking database an admission still open would otherwise commit a claim this read cannot see.
    /**
     * @return list<SlotClaim>
     */
    #[Override]
    public function held(): array
    {
        return $this->connection->transactional(static function (Connection $connection): array {
            $slots = new BuildSlots($connection);
            $slots->lockAdmission();

            return $slots->claims();
        });
    }
}
