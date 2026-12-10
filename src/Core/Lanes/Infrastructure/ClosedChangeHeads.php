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
    // Far below the parameter limit of any driver, so a long listing never makes the delete fail.
    private const int BATCH = 500;

    public function __construct(
        private EntityManagerInterface $manager,
    ) {
    }

    /**
     * @param list<ChangeId> $open
     */
    public function forget(string $project, array $open): void
    {
        $connection = $this->manager->getConnection();
        $stillOpen = array_flip(array_map(static fn (ChangeId $change): string => $change->value, $open));
        $queued = $connection->fetchFirstColumn('SELECT change_id FROM review_lane_head WHERE project = ?', [$project]);
        $closed = array_values(array_filter(array_map(strval(...), $queued), static fn (string $change): bool => !isset($stillOpen[$change])));

        foreach (array_chunk($closed, self::BATCH) as $batch) {
            $connection->executeStatement('DELETE FROM review_lane_head WHERE project = ? AND change_id IN (?)', [$project, $batch], [Types::STRING, ArrayParameterType::STRING]);
        }
    }
}
