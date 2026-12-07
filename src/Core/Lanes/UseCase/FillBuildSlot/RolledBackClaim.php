<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

// A claim rolled back in the database leaves what it flushed, the lift's ledger record among it, in the entity manager's identity map, where it would collide with the next ledger record, which SQLite gives the same position.
final readonly class RolledBackClaim
{
    public function __construct(
        private ManagerRegistry $doctrine,
    ) {
    }

    // A failed flush closes the entity manager for every holder, and a cleared closed manager stays closed, so it is reset through the registry, as the ledger does after its own failed flush; an open one is only cleared.
    public function forgetWhatItFlushed(): void
    {
        $manager = $this->doctrine->getManager();
        if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
            $this->doctrine->resetManager();

            return;
        }

        $manager->clear();
    }
}
