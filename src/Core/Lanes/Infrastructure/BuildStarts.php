<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

// The caller passes the instant instead of this class reading a clock, because the claim must charge its start to the same week whose standing admitted it, even when midnight passes between the two.
final readonly class BuildStarts
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    // On the caller's connection and inside its transaction, so the start commits or rolls back with the claim.
    public function record(string $project, DateTimeImmutable $startedAt): void
    {
        $this->connection->insert(
            'build_start',
            ['id' => Uuid::v7(), 'project' => $project, 'started_at' => $this->inUtc($startedAt)],
            ['id' => UuidType::NAME, 'project' => Types::STRING, 'started_at' => Types::DATETIME_IMMUTABLE],
        );
    }

    // Counted in PHP by the exact name, because a database compares names under the column's collation, which on MySQL and MariaDB counts "Alpha" as "alpha".
    /**
     * @return array<array-key, int>
     */
    public function thisWeek(DateTimeImmutable $now): array
    {
        $start = $this->startOfTheWeek($now);
        // Bounded at both ends, because a worker whose clock still reads Sunday must not count starts another worker already recorded on Monday.
        $projects = $this->connection->fetchFirstColumn(
            'SELECT project FROM build_start WHERE started_at >= ? AND started_at < ?',
            [$start, $start->modify('+7 days')],
            [Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE],
        );
        $starts = [];
        foreach (array_filter($projects, is_string(...)) as $project) {
            $starts[$project] = ($starts[$project] ?? 0) + 1;
        }

        return $starts;
    }

    // In UTC, because workers whose clocks run in different time zones must agree on when the week starts.
    private function startOfTheWeek(DateTimeImmutable $now): DateTimeImmutable
    {
        return $this->inUtc($now)->modify('monday this week')->setTime(0, 0);
    }

    private function inUtc(DateTimeImmutable $instant): DateTimeImmutable
    {
        return $instant->setTimezone(new DateTimeZone('UTC'));
    }
}
