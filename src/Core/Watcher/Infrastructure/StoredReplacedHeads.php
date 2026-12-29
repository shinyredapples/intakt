<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Watcher\Contract\ReplacedHeads;
use Intakt\Core\Watcher\Domain\StartedRound;

final readonly class StoredReplacedHeads implements ReplacedHeads
{
    public function __construct(
        private EntityManagerInterface $entities,
    ) {
    }

    // Stale without a requested withdrawal is the mark of a move alone, because StartedRounds::oweWithdrawalOnce() sets both flags in one transaction and markStaleOnce() is called only for a moved head; a round both moved and withdrawn proves nothing here. Counted and not loaded, because a loaded round would stay in the worker's entity manager and hide a later change of its row.
    public function wasReplaced(string $roundId): bool
    {
        return 0 < (int) $this->entities->createQuery(sprintf('SELECT COUNT(r.roundId) FROM %s r WHERE r.roundId = :round AND r.stale = true AND r.withdrawalRequested = false', StartedRound::class))
            ->setParameter('round', $roundId)
            ->getSingleScalarResult();
    }
}
