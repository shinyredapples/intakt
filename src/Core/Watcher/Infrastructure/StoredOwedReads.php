<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\OwedReads;
use Intakt\Core\Watcher\Domain\PendingHead;
use Intakt\Core\Watcher\Domain\SeenChange;

final readonly class StoredOwedReads implements OwedReads
{
    public function __construct(
        private EntityManagerInterface $entities,
    ) {
    }

    // A head read green is owed nothing, because its row can stay for a round that could not start yet, while its CI has ended.
    public function isOwedOn(ListedHead $head): bool
    {
        $query = sprintf(
            'SELECT COUNT(p.change) FROM %s p WHERE p.project = :project AND p.change = :change AND p.head = :head AND NOT EXISTS (SELECT s.change FROM %s s WHERE s.project = p.project AND s.change = p.change AND s.head = p.head AND s.greenHead = s.head AND s.greenSince IS NOT NULL)',
            PendingHead::class,
            SeenChange::class,
        );

        return 0 < (int) $this->entities->createQuery($query)
            ->setParameter('project', $head->project)
            ->setParameter('change', $head->change)
            ->setParameter('head', $head->head)
            ->getSingleScalarResult();
    }
}
