<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Events;
use Intakt\Core\Ledger\Contract\LedgerProjection;
use Intakt\Core\Ledger\Domain\EventRecord;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

// After the insert and before the commit of the flush that stores the row, so on SQLite a projection's state is written in the same transaction as the row and a rolled-back append leaves the state as it was; on another engine the append only checks the state under its lock and the next catch-up applies the row (DoctrineLedgerProjections::catchUpWith()).
#[AsDoctrineListener(event: Events::postPersist)]
final readonly class ProjectStoredEvents
{
    /**
     * @param iterable<LedgerProjection> $projections
     */
    public function __construct(
        #[AutowireIterator(LedgerProjection::class)]
        private iterable $projections,
        private DoctrineLedgerProjections $catchUp,
    ) {
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $record = $args->getObject();

        if (!$record instanceof EventRecord) {
            return;
        }

        foreach ($this->projections as $projection) {
            if ($projection->kind() === $record->kind()) {
                $this->catchUp->catchUpWith($projection, $record->position);
            }
        }
    }
}
