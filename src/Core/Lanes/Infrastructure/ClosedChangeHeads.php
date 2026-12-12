<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;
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
        $read = $connection->createQueryBuilder()->select('change_id')->from('review_lane_head')->where('project = ?')->setParameters([$project]);
        // A locking read elsewhere, because MySQL's repeatable read would otherwise answer from the listing's older snapshot and miss an entry the watcher's offer committed while the listing waited for its pending row; SQLite has no FOR UPDATE and serializes writers anyway.
        $queued = ($connection->getDatabasePlatform() instanceof SQLitePlatform ? $read : $read->forUpdate())->fetchFirstColumn();
        $closed = array_values(array_filter($queued, static fn (mixed $change): bool => is_string($change) && !isset($stillOpen[$change])));

        foreach (array_chunk($closed, self::BATCH) as $batch) {
            $connection->executeStatement('DELETE FROM review_lane_head WHERE project = ? AND change_id IN (?)', [$project, $batch], [Types::STRING, ArrayParameterType::STRING]);
        }
    }
}
