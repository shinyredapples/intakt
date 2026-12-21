<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

// Needed because a claim rolled back in the database leaves what it flushed, such as the task's transition, in the entity manager's identity map as if it were stored (the ledger releases its own records itself).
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
