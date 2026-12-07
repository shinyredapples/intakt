<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Domain\WeeklyStarts;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

// Both methods take the instant of the claim instead of reading the clock, so one reading serves the claim and its charge, also when the clock crosses into the next week between two readings.
final readonly class BuildStarts
{
    private const string UTC_INSTANT = 'utc_datetime_immutable';

    public function __construct(
        private EntityManagerInterface $manager,
    ) {
    }

    // The slot is written by this release only, so a start without one is the older release's claim. A plain insert on the connection, so it joins the caller's transaction and flushes nothing else the entity manager holds.
    public function record(string $project, DateTimeImmutable $at, ?int $slot = null): Uuid
    {
        $id = Uuid::v7();
        $this->manager->getConnection()->insert(
            'build_start',
            ['id' => $id, 'project' => $project, 'started_at' => $at, 'slot' => $slot],
            ['id' => UuidType::NAME, 'project' => Types::STRING, 'started_at' => self::UTC_INSTANT, 'slot' => Types::BIGINT],
        );

        return $id;
    }

    // Counted here, never by GROUP BY, because the column's collation may be case-insensitive and would count Alpha and alpha as one project.
    public function thisWeek(DateTimeImmutable $at): WeeklyStarts
    {
        $monday = $this->mondayOf($at);
        $projects = $this->manager->getConnection()->fetchFirstColumn(
            'SELECT project FROM build_start WHERE started_at >= ? AND started_at < ?',
            [$monday, $monday->modify('+7 days')],
            [self::UTC_INSTANT, self::UTC_INSTANT],
        );

        $counts = [];
        foreach (array_filter($projects, is_string(...)) as $project) {
            $counts[$project] = ($counts[$project] ?? 0) + 1;
        }

        return new WeeklyStarts($counts);
    }

    private function mondayOf(DateTimeImmutable $at): DateTimeImmutable
    {
        $day = $at->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);

        return $day->modify('-'.((int) $day->format('N') - 1).' days');
    }
}
