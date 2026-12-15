<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Watcher\Domain\SeenChange;

// Read from the watcher's record of the newest listing, because a replacement head is the pull request's current head as soon as it is listed, before CI writes any line of it.
final readonly class ListedHeads
{
    public function __construct(
        private EntityManagerInterface $entities,
    ) {
    }

    // Null for a pull request the newest listing of the project does not hold (closed, or not listed yet). As columns, so a row another worker's listing wrote since is read from the database and not from this worker's identity map.
    public function headOf(string $project, string $change): ?string
    {
        /** @var list<array{change: string, head: string}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT s.change AS change, s.head AS head FROM %s s WHERE s.project = :project', SeenChange::class))
            ->setParameter('project', $project)
            ->getArrayResult();

        return array_first(array_filter($rows, static fn (array $row): bool => ChangeAddress::sameChange($row['change'], $change)))['head'] ?? null;
    }
}
