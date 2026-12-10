<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildStart;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

// The project columns compare without case here, as MySQL's default collation does: SQLite's tables are rebuilt with NOCASE, MySQL and MariaDB already compare so, and PostgreSQL compares exactly anyway.
#[Group('persistence')]
#[CoversClass(BuildSlots::class)]
#[UsesClass(Branch::class)]
#[UsesClass(BuildStarts::class)]
#[UsesClass(BuildStart::class)]
#[UsesClass(LaneTasks::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(LaneTaskState::class)]
final class BuildSlotsCaseInsensitiveMarkTest extends KernelTestCase
{
    private const string NOW = '2026-12-07 12:00:00 UTC';

    public function testAClaimByTheOlderReleaseForAProjectThatDiffersOnlyInCaseLeavesTheLiveMarkInPlace(): void
    {
        $this->markAnUrgentBuild('Alpha', 7);

        $this->claimAsTheOlderRelease(2, 'alpha', 8);

        self::assertTrue($this->slots()->holdsABuildPastTheReviewCap());
    }

    public function testAMarkTakenAfterAnOlderStartOfAProjectThatDiffersOnlyInCaseStaysLive(): void
    {
        $this->claimAsTheOlderRelease(2, 'alpha', 8);

        $this->markAnUrgentBuild('Alpha', 7);

        self::assertTrue($this->slots()->holdsABuildPastTheReviewCap());
    }

    public function testAClaimByTheOlderReleaseForTheMarkedProjectStillEndsTheMark(): void
    {
        $this->markAnUrgentBuild('Alpha', 7);

        $this->claimAsTheOlderRelease(2, 'Alpha', 8);

        self::assertFalse($this->slots()->holdsABuildPastTheReviewCap());
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        if ($this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->comparingProjectsWithoutCase();
        }
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    private function comparingProjectsWithoutCase(): void
    {
        foreach (['lane_task', 'build_slot', 'build_start'] as $table) {
            $definitions = $this->connection()->fetchFirstColumn('SELECT sql FROM sqlite_master WHERE tbl_name = ? AND sql IS NOT NULL ORDER BY type DESC', [$table]);
            $this->connection()->executeStatement('DROP TABLE '.$table);
            foreach ($definitions as $definition) {
                self::assertIsString($definition);
                $this->connection()->executeStatement((string) preg_replace('/(project VARCHAR\(\d+\))/', '$1 COLLATE NOCASE', $definition));
            }
        }
    }

    private function markAnUrgentBuild(string $project, int $task): void
    {
        new LaneTasks($this->manager())->record($project, $task);
        $this->slots()->open(1);
        self::assertTrue($this->slots()->claim(Branch::of($project, $task, null), new SlotClaim($project, $task, 1, new DateTimeImmutable('2026-12-09T10:00:00Z'))));
        $this->slots()->holdABuildPastTheReviewCap(1, new BuildStarts($this->manager())->record($project, new MockClock(self::NOW)->now(), 1));
    }

    // Records no slot on the start row, because the release before this change writes none, and such a row is what ends a mark.
    private function claimAsTheOlderRelease(int $slot, string $project, int $task): void
    {
        new LaneTasks($this->manager())->record($project, $task);
        $this->slots()->open($slot);
        self::assertTrue($this->slots()->claim(Branch::of($project, $task, null), new SlotClaim($project, $task, $slot, new DateTimeImmutable('2026-12-09T10:00:00Z'))));
        new BuildStarts($this->manager())->record($project, new MockClock(self::NOW)->now());
    }

    private function slots(): BuildSlots
    {
        return new BuildSlots($this->connection());
    }
}
