<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use UnexpectedValueException;

final readonly class BuildStarts
{
    private const string MOMENT = 'utc_datetime_immutable';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    // On the caller's connection and inside its transaction, so a start is counted exactly when its claim commits.
    public function record(string $project): void
    {
        $this->connection->insert(
            'build_start',
            ['id' => Uuid::v7(), 'project' => $project, 'started_at' => $this->clock->now()],
            ['id' => UuidType::NAME, 'project' => Types::STRING, 'started_at' => self::MOMENT],
        );
    }

    // Sorted by project, so two readings of the same starts compare equal whatever order the engine groups them in.
    /**
     * @return array<string, int>
     */
    public function thisWeek(): array
    {
        $starts = [];
        foreach ($this->connection->fetchAllKeyValue(
            'SELECT project, COUNT(*) FROM build_start WHERE started_at >= ? GROUP BY project',
            [$this->mondayOfThisWeek()],
            [self::MOMENT],
        ) as $project => $count) {
            $starts[(string) $project] = is_numeric($count) ? (int) $count : throw new UnexpectedValueException('A count of build starts is not a number.');
        }
        ksort($starts, SORT_STRING);

        return $starts;
    }

    // Monday at midnight UTC, because the weekly share starts again at one moment for every project whatever the server's time zone.
    private function mondayOfThisWeek(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->modify('monday this week')->setTime(0, 0);
    }
}
