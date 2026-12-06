<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Plugin\Forge\Contract\OpenChange;
use LogicException;

// Plain statements only, as for the build slots, so every write is one conditional statement that works on each engine.
final readonly class ReviewLaneHeads
{
    private const string UTC_INSTANT = 'utc_datetime_immutable';

    public function __construct(
        private Connection $connection,
    ) {
    }

    // A duplicate means the head is queued already, which keeps its place.
    public function queue(string $project, OpenChange $change, DateTimeImmutable $at): void
    {
        try {
            $this->connection->insert(
                'review_lane_head',
                ['project' => $project, 'change_ref' => $change->id->value, 'head' => $change->head->hash, 'queued_at' => $at],
                ['project' => Types::STRING, 'change_ref' => Types::STRING, 'head' => Types::STRING, 'queued_at' => self::UTC_INSTANT],
            );
        } catch (UniqueConstraintViolationException) {
            return;
        }
    }

    // In queue order, so the lane reads the oldest place first.
    /**
     * @return list<ReviewLaneHead>
     */
    public function dueAt(DateTimeImmutable $now): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM review_lane_head WHERE in_review_since IS NULL AND (look_again_at IS NULL OR look_again_at <= ?) ORDER BY queued_at, project, change_ref',
            [$now],
            [self::UTC_INSTANT],
        );

        return array_map($this->headOf(...), $rows);
    }

    public function inReview(): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM review_lane_head WHERE in_review_since IS NOT NULL');

        return is_numeric($count) ? (int) $count : throw new LogicException('The count of heads in review is unreadable.');
    }

    // Only while the row still holds this head and no slot, so a head pushed or taken meanwhile is left as it is.
    public function lookAgain(ReviewLaneHead $head, ?DateTimeImmutable $pendingSince, DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            'UPDATE review_lane_head SET pending_since = ?, look_again_at = ? WHERE project = ? AND change_ref = ? AND head = ? AND in_review_since IS NULL',
            [$pendingSince, $at, $head->project, $head->change, $head->head],
            [self::UTC_INSTANT, self::UTC_INSTANT, Types::STRING, Types::STRING, Types::STRING],
        );
    }

    // False when the row no longer holds this head or another turn put it in review first.
    public function takeIntoReview(ReviewLaneHead $head, DateTimeImmutable $at): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE review_lane_head SET in_review_since = ?, look_again_at = NULL WHERE project = ? AND change_ref = ? AND head = ? AND in_review_since IS NULL',
            [$at, $head->project, $head->change, $head->head],
            [self::UTC_INSTANT, Types::STRING, Types::STRING, Types::STRING],
        );

        return 1 === $changed;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function headOf(array $row): ReviewLaneHead
    {
        return new ReviewLaneHead(
            $this->textOf($row['project']),
            $this->textOf($row['change_ref']),
            $this->textOf($row['head']),
            $this->momentOf($row['queued_at']) ?? throw new LogicException('A queued head has no place.'),
            $this->momentOf($row['pending_since']),
            $this->momentOf($row['look_again_at']),
            $this->momentOf($row['in_review_since']),
        );
    }

    private function textOf(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : throw new LogicException('A stored head is unreadable.');
    }

    private function momentOf(mixed $value): ?DateTimeImmutable
    {
        $moment = Type::getType(self::UTC_INSTANT)->convertToPHPValue($value, $this->connection->getDatabasePlatform());

        return null === $moment || $moment instanceof DateTimeImmutable ? $moment : throw new LogicException('A stored moment is unreadable.');
    }
}
