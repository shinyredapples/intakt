<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;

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
        return array_find($this->openHeadsOf($project), static fn (ListedHead $listed): bool => ChangeAddress::sameChange($listed->change, $change))?->head;
    }

    // A rerun can pass without a pending line or a new round, so only the watcher's current observation tells whether the red line still stands.
    public function wasReadGreen(ListedHead $listed): bool
    {
        $query = sprintf('SELECT COUNT(s.change) FROM %s s WHERE s.project = :project AND s.change = :change AND s.head = :head AND s.greenHead = s.head AND s.greenSince IS NOT NULL', SeenChange::class);

        return 0 < (int) $this->entities->createQuery($query)
            ->setParameter('project', $listed->project)
            ->setParameter('change', $listed->change)
            ->setParameter('head', $listed->head)
            ->getSingleScalarResult();
    }

    // With the address as the forge lists it, because the landing queue compares a head's address with the listing's exactly.
    public function lastReadOf(string $project, string $change): ?LastRead
    {
        /** @var list<array{change: string, head: string, updatedAt: string, listedAt: ?string, ownerReadUpdatedAt: ?string}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT s.change AS change, s.head AS head, s.updatedAt AS updatedAt, s.listedAt AS listedAt, s.ownerReadUpdatedAt AS ownerReadUpdatedAt FROM %s s WHERE s.project = :project ORDER BY s.change', SeenChange::class))
            ->setParameter('project', $project)
            ->getArrayResult();
        $row = array_find($rows, static fn (array $row): bool => ChangeAddress::sameChange($row['change'], $change));

        return null === $row ? null : new LastRead(
            $project,
            new OpenChange(new ChangeId($row['change']), new CommitId($row['head']), SeenChange::momentIn($row['updatedAt'])),
            null === $row['listedAt'] ? null : SeenChange::momentIn($row['listedAt']),
            null === $row['ownerReadUpdatedAt'] ? null : SeenChange::momentIn($row['ownerReadUpdatedAt']),
        );
    }

    /**
     * @return list<ListedHead>
     */
    public function openHeadsOf(string $project): array
    {
        /** @var list<array{change: string, head: string}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT s.change AS change, s.head AS head FROM %s s WHERE s.project = :project ORDER BY s.change', SeenChange::class))
            ->setParameter('project', $project)
            ->getArrayResult();

        return array_map(static fn (array $row): ListedHead => new ListedHead($project, $row['change'], $row['head']), $rows);
    }
}
