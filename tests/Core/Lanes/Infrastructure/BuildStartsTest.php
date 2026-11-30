<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\BuildStart;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(BuildStarts::class)]
#[CoversClass(BuildStart::class)]
final class BuildStartsTest extends KernelTestCase
{
    public function testStartsAreCountedPerProject(): void
    {
        $clock = new MockClock('2026-11-25 12:00:00', 'UTC');
        $this->startsOn($clock)->record('beta');
        $this->startsOn($clock)->record('alpha');
        $this->startsOn($clock)->record('beta');

        self::assertSame(['alpha' => 1, 'beta' => 2], $this->startsOn($clock)->thisWeek());
    }

    // On SQLite the column is made case-insensitive here, as MySQL's default collation makes it, so a count the engine grouped would merge the two projects.
    public function testTwoProjectsWhoseNamesDifferOnlyInCaseAreCountedApartUnderACaseInsensitiveCollation(): void
    {
        $connection = $this->manager()->getConnection();
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $connection->executeStatement('DROP TABLE build_start');
            $connection->executeStatement('CREATE TABLE build_start (id BLOB NOT NULL PRIMARY KEY, project VARCHAR(255) NOT NULL COLLATE NOCASE, started_at DATETIME NOT NULL)');
        }
        $clock = new MockClock('2026-11-25 12:00:00', 'UTC');
        $this->startsOn($clock)->record('alpha');
        $this->startsOn($clock)->record('ALPHA');

        self::assertSame(['ALPHA' => 1, 'alpha' => 1], $this->startsOn($clock)->thisWeek());
    }

    public function testAStartOnSundayJustBeforeMidnightCountsForNothingOnMonday(): void
    {
        $clock = new MockClock('2026-11-29 23:59:59', 'UTC');
        $this->startsOn($clock)->record('alpha');

        $clock->modify('2026-11-30 00:00:00');

        self::assertSame([], $this->startsOn($clock)->thisWeek());
    }

    public function testAStartAtMondayMidnightCountsForTheWholeWeek(): void
    {
        $clock = new MockClock('2026-11-30 00:00:00', 'UTC');
        $this->startsOn($clock)->record('alpha');

        $clock->modify('2026-12-06 23:59:59');

        self::assertSame(['alpha' => 1], $this->startsOn($clock)->thisWeek());
    }

    // Monday 00:30 in Berlin is still Sunday in UTC, so the week has not started again yet.
    public function testTheWeekStartsAtMidnightUtcWhateverTheClocksZone(): void
    {
        $clock = new MockClock('2026-11-29 22:00:00', 'UTC');
        $this->startsOn($clock)->record('alpha');
        $berlin = new MockClock('2026-11-30 00:30:00', 'Europe/Berlin');

        self::assertSame(['alpha' => 1], $this->startsOn($berlin)->thisWeek());
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        $manager = $this->manager();
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
    }

    private function startsOn(MockClock $clock): BuildStarts
    {
        return new BuildStarts($this->manager()->getConnection(), $clock);
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
