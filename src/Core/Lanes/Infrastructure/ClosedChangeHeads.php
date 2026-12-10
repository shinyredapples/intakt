<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Plugin\Forge\Contract\ChangeId;

// Every entry of a closed pull request goes, handed over or not, because a closed pull request gets no review and an entry marked finished would hold the review cap for good.
final readonly class ClosedChangeHeads
{
    public function __construct(
        private EntityManagerInterface $manager,
    ) {
    }

    /**
     * @param list<ChangeId> $open
     */
    public function forget(string $project, array $open): void
    {
        $stillOpen = array_map(static fn (ChangeId $change): string => $change->value, $open);
        // An empty NOT IN list is no valid SQL, so a listing with no open pull request removes the project's every entry.
        [$closed, $parameters, $types] = [] === $stillOpen
            ? ['', [$project], [Types::STRING]]
            : [' AND change_id NOT IN (?)', [$project, $stillOpen], [Types::STRING, ArrayParameterType::STRING]];

        $this->manager->getConnection()->executeStatement('DELETE FROM review_lane_head WHERE project = ?'.$closed, $parameters, $types);
    }
}
