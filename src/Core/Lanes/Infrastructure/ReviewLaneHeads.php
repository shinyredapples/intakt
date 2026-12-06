<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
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

    // A duplicate means the change is queued already, which keeps its place.
    public function queue(string $project, OpenChange $change, DateTimeImmutable $at): void
    {
        try {
            $this->connection->insert(
                'review_lane_head',
                ['project' => $project, 'change_ref' => $change->id->value, 'head' => $change->head->hash, 'queued_at' => $at],
                ['project' => Types::STRING, 'change_ref' => Types::STRING, 'head' => Types::STRING, 'queued_at' => self::UTC_INSTANT],
            );
        } catch (UniqueConstraintViolationException) {
            $this->replaceTheHeadOf($project, $change);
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

    // Only while the row still holds this head and no slot, so a head pushed or taken meanwhile is left as it is; a stored pending moment is never replaced, because another turn may have saved an earlier one meanwhile.
    public function lookAgain(ReviewLaneHead $head, ?DateTimeImmutable $pendingSince, ?DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            'UPDATE review_lane_head SET pending_since = COALESCE(pending_since, ?), look_again_at = ? WHERE project = ? AND change_ref = ? AND head = ? AND in_review_since IS NULL',
            [$pendingSince, $at, $head->project, $head->change, $head->head],
            [self::UTC_INSTANT, self::UTC_INSTANT, Types::STRING, Types::STRING, Types::STRING],
        );
    }

    // Conditional, because a push or another turn may have changed the row since it was read: then nothing is written and the caller takes nothing.
    public function takeIntoReview(ReviewLaneHead $head, DateTimeImmutable $at): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE review_lane_head SET in_review_since = ?, look_again_at = NULL WHERE project = ? AND change_ref = ? AND head = ? AND in_review_since IS NULL',
            [$at, $head->project, $head->change, $head->head],
            [self::UTC_INSTANT, Types::STRING, Types::STRING, Types::STRING],
        );

        return 1 === $changed;
    }

    // A new head starts its CI wait afresh and needs its own admission, because the old head's CI and review say nothing about it (docs/design/05-architecture/08-merge.md#waiting-for-ci); the change keeps its place.
    private function replaceTheHeadOf(string $project, OpenChange $change): void
    {
        $this->connection->executeStatement(
            'UPDATE review_lane_head SET head = ?, pending_since = NULL, look_again_at = NULL, in_review_since = NULL WHERE project = ? AND change_ref = ? AND head <> ?',
            [$change->head->hash, $project, $change->id->value, $change->head->hash],
            [Types::STRING, Types::STRING, Types::STRING, Types::STRING],
        );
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
        $moment = $this->connection->convertToPHPValue($value, self::UTC_INSTANT);

        return null === $moment || $moment instanceof DateTimeImmutable ? $moment : throw new LogicException('A stored moment is unreadable.');
    }
}
