<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

// Every write is one plain conditional statement, so two turns that read the same row never overwrite each other's facts, on SQLite, PostgreSQL, MySQL and MariaDB alike.
final readonly class ReviewLaneHeads
{
    private const string UTC_INSTANT = 'utc_datetime_immutable';
    // Each lost attempt means a competing turn inserted or took the change's head meanwhile, so a few attempts cover every real interleaving and an endless race still fails loudly.
    private const int QUEUE_ATTEMPTS = 3;

    public function __construct(
        private EntityManagerInterface $manager,
    ) {
    }

    // A head for a change in review has no queued row, because the review took it out, so it is inserted as the change's next turn.
    public function queue(PushedHead $pushed, DateTimeImmutable $at): void
    {
        $attempt = 1;
        while (!$this->tryToQueue($pushed, $at, $attempt)) {
            ++$attempt;
        }
    }

    public function queued(string $project, ChangeId $change): ?ReviewLaneHead
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT id, project, change_id, head, look_again_at, pending_since, ci_finished_at, looks, ci_mark_look FROM review_lane_head WHERE project = ? AND change_id = ?',
            [$project, $change->value],
        );

        return false === $row ? null : $this->headOf($row);
    }

    // Oldest look-again time first, so a head that has waited longest is looked at first.
    /**
     * @return list<ReviewLaneHead>
     */
    public function due(DateTimeImmutable $at): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT id, project, change_id, head, look_again_at, pending_since, ci_finished_at, looks, ci_mark_look FROM review_lane_head WHERE look_again_at <= ? ORDER BY look_again_at, id',
            [$at],
            [self::UTC_INSTANT],
        );

        return array_map($this->headOf(...), $rows);
    }

    // Written only while empty, so a later turn, whatever its read found, never moves the first pending read.
    public function recordPending(ReviewLaneHead $queued, DateTimeImmutable $at): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET pending_since = ? WHERE id = ? AND pending_since IS NULL',
            [$at, $queued->id],
            [self::UTC_INSTANT, UuidType::NAME],
        );
    }

    // The increment and its read-back share one transaction, so the increment's row lock holds the number until it is read back and two looks never take the same one; null when a replacement or a review took the entry away.
    public function startLook(ReviewLaneHead $queued): ?int
    {
        return $this->connection()->transactional(static function (Connection $connection) use ($queued): ?int {
            if (0 === $connection->executeStatement('UPDATE review_lane_head SET looks = looks + 1 WHERE id = ?', [$queued->id], [UuidType::NAME])) {
                return null;
            }

            $number = $connection->fetchOne('SELECT looks FROM review_lane_head WHERE id = ?', [$queued->id], [UuidType::NAME]);

            return is_numeric($number) ? (int) $number : null;
        });
    }

    // Keyed by the entry's id, which every replacement renews, so a look at a replaced head never marks the newer head's CI finished; the first finished moment stays, while the mark's look moves on.
    public function recordFinished(ReviewLaneHead $queued, DateTimeImmutable $at, int $look): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET ci_finished_at = COALESCE(ci_finished_at, ?), ci_mark_look = ? WHERE id = ? AND (ci_mark_look IS NULL OR ci_mark_look < ?)',
            [$at, $look, $queued->id, $look],
            [self::UTC_INSTANT, Types::INTEGER, UuidType::NAME, Types::INTEGER],
        );
    }

    // Keyed by the entry's id like recordFinished(), so a red look at a replaced head never takes the newer head's finished CI away, and a red look that started earlier never takes away what a later look found green.
    public function recordFailed(ReviewLaneHead $queued, int $look): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET ci_finished_at = NULL, ci_mark_look = ? WHERE id = ? AND (ci_mark_look IS NULL OR ci_mark_look < ?)',
            [$look, $queued->id, $look],
            [Types::INTEGER, UuidType::NAME, Types::INTEGER],
        );
    }

    // Install-wide, because the reviewers the review cap protects review the heads of every project.
    /**
     * @return list<HeadWait>
     */
    public function waits(): array
    {
        return array_map(
            static fn (mixed $finishedAt): HeadWait => null === $finishedAt ? HeadWait::ForCi : HeadWait::ForReviewer,
            $this->connection()->fetchFirstColumn('SELECT ci_finished_at FROM review_lane_head'),
        );
    }

    // Keyed by the entry's id, which every replacement renews, so a turn that read a replaced entry leaves the newer one alone, even when the same head was pushed again.
    public function lookAgainAt(ReviewLaneHead $queued, DateTimeImmutable $at): void
    {
        $this->connection()->executeStatement(
            'UPDATE review_lane_head SET look_again_at = ? WHERE id = ?',
            [$at, $queued->id],
            [self::UTC_INSTANT, UuidType::NAME],
        );
    }

    // Removes the entry only while it is still the queued one, so a newer head queued meanwhile stays for the next turn.
    public function takeForReview(ReviewLaneHead $queued): bool
    {
        return 1 === $this->connection()->executeStatement(
            'DELETE FROM review_lane_head WHERE id = ?',
            [$queued->id],
            [UuidType::NAME],
        );
    }

    // One transaction, so a write that fails part way leaves every head of the turn as it was, and the next turn can try again.
    /**
     * @template T
     *
     * @param Closure(): T $writes
     *
     * @return T
     */
    public function inOneTransaction(Closure $writes): mixed
    {
        return $this->connection()->transactional(static fn (): mixed => $writes());
    }

    private function tryToQueue(PushedHead $pushed, DateTimeImmutable $at, int $attempt): bool
    {
        if ($this->replace($pushed, $at) || $this->holds($pushed)) {
            return true;
        }

        try {
            $this->insert($pushed, $at);

            return true;
        } catch (UniqueConstraintViolationException $lost) {
            // Another turn inserted a head for the change after the update, and a review may take that row before the next attempt, so the attempt starts over.
            return self::QUEUE_ATTEMPTS === $attempt ? throw $lost : false;
        }
    }

    // A new id marks the replacement as a new entry; the same head queued again matches no row here and is held already, so it keeps its times: nothing about its CI changed.
    private function replace(PushedHead $pushed, DateTimeImmutable $at): bool
    {
        return 0 < $this->connection()->executeStatement(
            'UPDATE review_lane_head SET id = ?, head = ?, look_again_at = ?, pending_since = NULL, ci_finished_at = NULL, looks = 0, ci_mark_look = NULL WHERE project = ? AND change_id = ? AND head <> ?',
            [Uuid::v7(), $pushed->head->hash, $at, $pushed->project, $pushed->change->value, $pushed->head->hash],
            [UuidType::NAME, Types::STRING, self::UTC_INSTANT, Types::STRING, Types::STRING, Types::STRING],
        );
    }

    private function holds(PushedHead $pushed): bool
    {
        return false !== $this->connection()->fetchOne(
            'SELECT 1 FROM review_lane_head WHERE project = ? AND change_id = ? AND head = ?',
            [$pushed->project, $pushed->change->value, $pushed->head->hash],
        );
    }

    private function insert(PushedHead $pushed, DateTimeImmutable $at): void
    {
        $this->connection()->insert(
            'review_lane_head',
            ['id' => Uuid::v7(), 'project' => $pushed->project, 'change_id' => $pushed->change->value, 'head' => $pushed->head->hash, 'look_again_at' => $at, 'pending_since' => null, 'ci_finished_at' => null, 'looks' => 0, 'ci_mark_look' => null],
            ['id' => UuidType::NAME, 'project' => Types::STRING, 'change_id' => Types::STRING, 'head' => Types::STRING, 'look_again_at' => self::UTC_INSTANT, 'pending_since' => self::UTC_INSTANT, 'ci_finished_at' => self::UTC_INSTANT, 'looks' => Types::INTEGER, 'ci_mark_look' => Types::INTEGER],
        );
    }

    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function headOf(array $row): ReviewLaneHead
    {
        $connection = $this->connection();
        $id = $connection->convertToPHPValue($row['id'], UuidType::NAME);
        $lookAgainAt = $connection->convertToPHPValue($row['look_again_at'], self::UTC_INSTANT);
        $pendingSince = $connection->convertToPHPValue($row['pending_since'], self::UTC_INSTANT);
        $ciFinishedAt = $connection->convertToPHPValue($row['ci_finished_at'], self::UTC_INSTANT);
        assert($id instanceof Uuid && $lookAgainAt instanceof DateTimeImmutable && (null === $pendingSince || $pendingSince instanceof DateTimeImmutable));
        assert((null === $ciFinishedAt || $ciFinishedAt instanceof DateTimeImmutable) && is_numeric($row['looks']) && (null === $row['ci_mark_look'] || is_numeric($row['ci_mark_look'])));
        assert(is_string($row['project']) && is_string($row['change_id']) && is_string($row['head']));

        return new ReviewLaneHead($id, $row['project'], $row['change_id'], $row['head'], $lookAgainAt, $pendingSince, $ciFinishedAt, (int) $row['looks'], null === $row['ci_mark_look'] ? null : (int) $row['ci_mark_look']);
    }
}
