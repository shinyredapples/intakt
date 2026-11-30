<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\BuildStart;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(BuildStarts::class)]
#[CoversClass(BuildStart::class)]
final class BuildStartsTest extends KernelTestCase
{
    // A Wednesday, because the week's Monday must lie days in the past.
    private const string NOW = '2026-11-25 12:00:00 UTC';

    public function testStartsAreCountedPerProject(): void
    {
        $this->recordAt(self::NOW, 'alpha', 'beta', 'alpha');

        self::assertSame(['alpha' => 2, 'beta' => 1], $this->startsAt(self::NOW));
    }

    public function testStartsAreCountedByExactProjectNameSoAPrefixOrAnotherCaseCountsNone(): void
    {
        $this->recordAt(self::NOW, 'alpha', 'alpha-two', 'Alpha', 'alph');

        self::assertSame(['Alpha' => 1, 'alph' => 1, 'alpha' => 1, 'alpha-two' => 1], $this->startsAt(self::NOW));
    }

    #[TestWith(['2026-11-23 00:00:00 UTC', 1], 'Monday at midnight counts')]
    #[TestWith(['2026-11-22 23:59:59 UTC', 0], 'Sunday before midnight does not')]
    public function testOnlyStartsSinceMondayMidnightCountAgainstAShare(string $startedAt, int $counted): void
    {
        $this->recordAt($startedAt, 'alpha');

        self::assertSame($counted, $this->startsAt(self::NOW)['alpha'] ?? 0);
    }

    // A Sunday evening west of UTC is already Monday in UTC, so the week reads as a new one.
    public function testTheWeekStartsOnMondayInUtcWhateverTheClocksTimeZone(): void
    {
        $this->recordAt('2026-11-29 12:00:00 UTC', 'alpha');

        self::assertSame([], $this->startsAt('2026-11-29 20:00:00 America/New_York'));
        self::assertSame(['alpha' => 1], $this->startsAt('2026-11-29 18:00:00 America/New_York'));
    }

    // Clocks of two workers can disagree at the rollover, so the one still on Sunday must not count Monday's starts.
    public function testAStartRecordedInTheNextWeekDoesNotCountInTheWeekBeingRead(): void
    {
        $this->recordAt('2026-11-30 00:00:00 UTC', 'alpha');

        self::assertSame([], $this->startsAt('2026-11-29 23:59:59 UTC'));
    }

    public function testAStartRecordedInATransactionRolledBackCountsNone(): void
    {
        $this->connection()->beginTransaction();
        $this->recordAt(self::NOW, 'alpha');
        $this->connection()->rollBack();

        self::assertSame([], $this->startsAt(self::NOW));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema([$this->manager()->getClassMetadata(BuildStart::class)]);
    }

    private function recordAt(string $now, string ...$projects): void
    {
        $starts = new BuildStarts($this->connection());
        foreach ($projects as $project) {
            $starts->record($project, new MockClock($now)->now());
        }
    }

    /**
     * @return array<array-key, int>
     */
    private function startsAt(string $now): array
    {
        $starts = new BuildStarts($this->connection())->thisWeek(new MockClock($now)->now());
        // Sorted by name, because a server returns the rows in no promised order.
        ksort($starts, SORT_STRING);

        return $starts;
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
