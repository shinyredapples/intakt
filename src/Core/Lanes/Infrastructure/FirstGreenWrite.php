<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Symfony\Bridge\Doctrine\Types\UuidType;

// The mark advances first, so its row lock holds off every other look's write before the finished moment is tested: an older red look cannot clear it between the two statements, and a look a newer look or a clear outran writes nothing.
final readonly class FirstGreenWrite
{
    public function __construct(
        private ReviewLaneHead $queued,
        private DateTimeImmutable $at,
        private int $look,
    ) {
    }

    public function __invoke(Connection $connection): bool
    {
        if (!$this->advancesTheMark($connection)) {
            return false;
        }

        return 1 === $connection->executeStatement(
            'UPDATE review_lane_head SET ci_finished_at = ? WHERE id = ? AND ci_finished_at IS NULL',
            [$this->at, $this->queued->id],
            [ReviewLaneHeads::UTC_INSTANT, UuidType::NAME],
        );
    }

    private function advancesTheMark(Connection $connection): bool
    {
        return 1 === $connection->executeStatement(
            'UPDATE review_lane_head SET ci_mark_look = ?, '.ReviewLaneHeads::RUN_SEEN.' WHERE id = ? AND (ci_mark_look IS NULL OR ci_mark_look < ?)',
            [$this->look, $this->look, $this->look, $this->queued->id, $this->look],
            [Types::INTEGER, Types::INTEGER, Types::INTEGER, UuidType::NAME, Types::INTEGER],
        );
    }
}
