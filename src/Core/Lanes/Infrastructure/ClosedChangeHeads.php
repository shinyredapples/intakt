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

    // The read takes no lock, so the listing never locks an open change's entry, which a round start deletes before its pending row while the listing holds that pending row. The deletes name only closed changes, by key, so they lock nothing else; a delete is a current write, so a change the caller knows closed loses an entry its offer committed after this transaction's snapshot (MySQL's repeatable read) too.
    /**
     * @param list<ChangeId> $open
     * @param list<ChangeId> $knownClosed
     */
    public function forget(string $project, array $open, array $knownClosed): void
    {
        $connection = $this->manager->getConnection();
        $stillOpen = array_flip(array_map(static fn (ChangeId $change): string => $change->value, $open));
        $queued = array_filter($connection->fetchFirstColumn('SELECT change_id FROM review_lane_head WHERE project = ?', [$project]), is_string(...));
        $candidates = array_unique([...$queued, ...array_map(static fn (ChangeId $change): string => $change->value, $knownClosed)]);
        $closed = array_values(array_filter($candidates, static fn (string $change): bool => !isset($stillOpen[$change])));

        foreach (array_chunk($closed, self::BATCH) as $batch) {
            $connection->executeStatement('DELETE FROM review_lane_head WHERE project = ? AND change_id IN (?)', [$project, $batch], [Types::STRING, ArrayParameterType::STRING]);
        }
    }
}
