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
        return $this->of($project, $change)?->head;
    }

    // With the address as the forge lists it, because the landing queue compares a head's address with the listing's exactly.
    public function of(string $project, string $change): ?ListedHead
    {
        /** @var list<array{change: string, head: string}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT s.change AS change, s.head AS head FROM %s s WHERE s.project = :project', SeenChange::class))
            ->setParameter('project', $project)
            ->getArrayResult();

        $listed = array_find($rows, static fn (array $row): bool => ChangeAddress::sameChange($row['change'], $change));

        return null === $listed ? null : new ListedHead($project, $listed['change'], $listed['head']);
    }
}
