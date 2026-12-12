<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Intakt\Core\Budget\Contract\SharedHold;
use NoDiscard;
use RuntimeException;
use Symfony\Component\Clock\ClockInterface;

// Plain statements that run on SQLite, PostgreSQL, MySQL and MariaDB alike (no ON CONFLICT), so two owners placing one hold at once both land and the later write sets its end.
final readonly class OwnerHolds
{
    private const string TABLE = 'budget_owner_hold';

    private const string AT = 'utc_datetime_immutable';

    // Tried again after a lost insert, because a resume may delete the other owner's row before this one moves its end; a placement that never lands fails instead of reporting an end it did not write.
    private const int ATTEMPTS = 3;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    public function place(SharedHold $hold, DateTimeImmutable $until): void
    {
        for ($attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt) {
            if ($this->moveEnd($hold, $until) > 0 || $this->standsAt($hold, $until)) {
                return;
            }

            if ($this->insert($hold, $until)) {
                return;
            }
        }

        throw new RuntimeException(sprintf('The %s hold could not be placed: other commands kept changing it.', $hold->value));
    }

    // True only when the hold was still in effect, so the owner learns whether anything changed; a lapsed row stays, inert, until the next placement moves it.
    #[NoDiscard]
    public function lift(SharedHold $hold): bool
    {
        return $this->connection->executeStatement(
            'DELETE FROM '.self::TABLE.' WHERE hold = ? AND until > ?',
            [$hold->value, $this->clock->now()],
            [ParameterType::STRING, self::AT],
        ) > 0;
    }

    // Null unless the hold is in effect, as lift() counts it.
    public function endOf(SharedHold $hold): ?DateTimeImmutable
    {
        $until = $this->connection->fetchOne(
            'SELECT until FROM '.self::TABLE.' WHERE hold = ? AND until > ?',
            [$hold->value, $this->clock->now()],
            [ParameterType::STRING, self::AT],
        );

        if (false === $until) {
            return null;
        }

        $end = $this->connection->convertToPHPValue($until, self::AT);
        if (!$end instanceof DateTimeImmutable) {
            throw new RuntimeException(sprintf('The end of the %s hold could not be read.', $hold->value));
        }

        return $end;
    }

    private function moveEnd(SharedHold $hold, DateTimeImmutable $until): int
    {
        return (int) $this->connection->update(
            self::TABLE,
            ['until' => $until, 'placed_at' => $this->clock->now()],
            ['hold' => $hold->value],
            ['until' => self::AT, 'placed_at' => self::AT, 'hold' => ParameterType::STRING],
        );
    }

    // MySQL and MariaDB count only changed rows, so an update that found the row already at this end answers 0 although the end is written.
    private function standsAt(SharedHold $hold, DateTimeImmutable $until): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM '.self::TABLE.' WHERE hold = ? AND until = ?',
            [$hold->value, $until],
            [ParameterType::STRING, self::AT],
        );
    }

    // False when another owner's command inserted the row after this one found none, so the next attempt moves that row's end.
    private function insert(SharedHold $hold, DateTimeImmutable $until): bool
    {
        try {
            $this->connection->insert(
                self::TABLE,
                ['hold' => $hold->value, 'until' => $until, 'placed_at' => $this->clock->now()],
                ['hold' => ParameterType::STRING, 'until' => self::AT, 'placed_at' => self::AT],
            );
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }
}
