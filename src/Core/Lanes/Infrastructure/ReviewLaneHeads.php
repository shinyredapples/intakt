<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

// Every write is one plain conditional statement, so two turns that read the same row never overwrite each other's facts, on SQLite, PostgreSQL, MySQL and MariaDB alike.
final readonly class ReviewLaneHeads
{
    private const string UTC_INSTANT = 'utc_datetime_immutable';

    public function __construct(
        private EntityManagerInterface $manager,
    ) {
    }

    // A head for a change in review has no queued row, because the review took it out, so it is inserted as the change's next turn.
    public function queue(string $project, ChangeId $change, CommitId $head, DateTimeImmutable $at): void
    {
        if ($this->replace($project, $change, $head, $at)) {
            return;
        }

        try {
            $this->insert($project, $change, $head, $at);
        } catch (UniqueConstraintViolationException) {
            // Another turn inserted a head for the change between the update and the insert, so this newer head replaces it.
            $this->replace($project, $change, $head, $at);
        }
    }

    public function queued(string $project, ChangeId $change): ?ReviewLaneHead
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT id, project, change_id, head, look_again_at, pending_since FROM review_lane_head WHERE project = ? AND change_id = ?',
            [$project, $change->value],
        );

        return false === $row ? null : $this->headOf($row);
    }

    // Written only while empty, so a later turn, whatever its read found, never moves the first pending read.
    public function recordPending(ReviewLaneHead $queued, DateTimeImmutable $at): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET pending_since = ? WHERE project = ? AND change_id = ? AND head = ? AND pending_since IS NULL',
            [$at, $queued->project, $queued->change, $queued->head],
            [self::UTC_INSTANT, Types::STRING, Types::STRING, Types::STRING],
        );
    }

    // Keyed by the head as well, so a turn that read a replaced head leaves the newer head's times alone.
    public function lookAgainAt(ReviewLaneHead $queued, DateTimeImmutable $at): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET look_again_at = ? WHERE project = ? AND change_id = ? AND head = ?',
            [$at, $queued->project, $queued->change, $queued->head],
            [self::UTC_INSTANT, Types::STRING, Types::STRING, Types::STRING],
        );
    }

    // Removes the head only while it is still the queued one, so a newer head queued meanwhile stays for the next turn.
    public function takeForReview(ReviewLaneHead $queued): bool
    {
        return 1 === $this->connection()->executeStatement(
            'DELETE FROM review_lane_head WHERE project = ? AND change_id = ? AND head = ?',
            [$queued->project, $queued->change, $queued->head],
        );
    }

    // The same head queued again matches no row here and meets the unique index on insert, so it keeps its times: nothing about its CI changed.
    private function replace(string $project, ChangeId $change, CommitId $head, DateTimeImmutable $at): bool
    {
        return 0 < $this->connection()->executeStatement(
            'UPDATE review_lane_head SET head = ?, look_again_at = ?, pending_since = NULL WHERE project = ? AND change_id = ? AND head <> ?',
            [$head->hash, $at, $project, $change->value, $head->hash],
            [Types::STRING, self::UTC_INSTANT, Types::STRING, Types::STRING, Types::STRING],
        );
    }

    private function insert(string $project, ChangeId $change, CommitId $head, DateTimeImmutable $at): void
    {
        $this->connection()->insert(
            'review_lane_head',
            ['id' => Uuid::v7(), 'project' => $project, 'change_id' => $change->value, 'head' => $head->hash, 'look_again_at' => $at, 'pending_since' => null],
            ['id' => UuidType::NAME, 'project' => Types::STRING, 'change_id' => Types::STRING, 'head' => Types::STRING, 'look_again_at' => self::UTC_INSTANT, 'pending_since' => self::UTC_INSTANT],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function headOf(array $row): ReviewLaneHead
    {
        $platform = $this->connection()->getDatabasePlatform();
        $instant = Type::getType(self::UTC_INSTANT);
        $id = Type::getType(UuidType::NAME)->convertToPHPValue($row['id'], $platform);
        $lookAgainAt = $instant->convertToPHPValue($row['look_again_at'], $platform);
        $pendingSince = $instant->convertToPHPValue($row['pending_since'], $platform);
        assert($id instanceof Uuid && $lookAgainAt instanceof DateTimeImmutable && (null === $pendingSince || $pendingSince instanceof DateTimeImmutable));
        assert(is_string($row['project']) && is_string($row['change_id']) && is_string($row['head']));

        return new ReviewLaneHead($id, $row['project'], $row['change_id'], $row['head'], $lookAgainAt, $pendingSince);
    }

    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }
}
