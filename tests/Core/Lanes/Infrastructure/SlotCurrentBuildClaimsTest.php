<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\SlotCurrentBuildClaims;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

// Two connections, because the read must meet an admission another connection holds open. The reading one gives up at once (SQLite) or after a short lock wait, so a wait is seen instead of a hang.
#[Group('persistence')]
#[CoversClass(SlotCurrentBuildClaims::class)]
#[CoversClass(BuildSlots::class)]
#[UsesClass(SlotClaim::class)]
#[UsesClass(Branch::class)]
#[UsesClass(LaneTaskState::class)]
final class SlotCurrentBuildClaimsTest extends KernelTestCase
{
    // Named here, because DBAL maps PostgreSQL's lock_not_available to no RetryableException of its own.
    private const string LOCK_NOT_AVAILABLE = '55P03';

    private Connection $second;

    public function testAClaimReadAfterItsAdmissionCommitsKeepsItsSlotProjectTaskAndExactMoment(): void
    {
        $claim = new SlotClaim('demo', 7, 2, new DateTimeImmutable('2026-12-15T10:00:00.123456Z'));
        $this->first()->beginTransaction();
        $this->admit($claim);
        $this->first()->commit();

        $held = new SlotCurrentBuildClaims($this->second)->held();

        self::assertEquals([$claim], $held);
        self::assertSame('1797328800123456', $held[0]->claimedAt->format('Uu'));
        self::assertSame('UTC', $held[0]->claimedAt->getTimezone()->getName());
    }

    // A row-locking database makes the read wait for the admission lock; SQLite reads what was committed, since an admission that held its write lock before a hold committed has committed too.
    public function testAReadWhileAnAdmissionIsOpenNeverReturnsItsClaimBeforeItCommits(): void
    {
        $claim = new SlotClaim('demo', 7, 2, new DateTimeImmutable('2026-12-15T10:00:00Z'));
        $this->first()->beginTransaction();
        $this->admit($claim);

        $whileOpen = $this->heldOrRefused();
        $this->first()->commit();
        $afterCommit = new SlotCurrentBuildClaims($this->second)->held();

        self::assertSame($this->second->getDatabasePlatform() instanceof SQLitePlatform ? [] : 'refused', $whileOpen);
        self::assertEquals([$claim], $afterCommit);
    }

    public function testFreeSlotsAndSlotsHeldWithoutAClaimMomentAreLeftOut(): void
    {
        $claim = new SlotClaim('demo', 7, 2, new DateTimeImmutable('2026-12-15T10:00:00Z'));
        $this->admit($claim);
        $this->admit(new SlotClaim('demo', 8, 3, new DateTimeImmutable('2026-12-15T10:00:00Z')));
        $this->first()->executeStatement('UPDATE build_slot SET claimed_at = NULL WHERE number = 3');

        self::assertEquals([$claim], new SlotCurrentBuildClaims($this->second)->held());
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());

        $slots = new BuildSlots($this->first());
        foreach ([BuildSlots::ADMISSION_SLOT, 2, 3] as $number) {
            $slots->open($number);
        }

        foreach ([7, 8] as $task) {
            $this->first()->insert(
                'lane_task',
                ['id' => Uuid::v7(), 'project' => 'demo', 'task' => $task, 'state' => LaneTaskState::Waiting->value],
                ['id' => UuidType::NAME],
            );
        }

        $this->second = DriverManager::getConnection($this->first()->getParams());
        $this->waitingBriefly($this->second);
    }

    protected function tearDown(): void
    {
        $this->second->close();

        parent::tearDown();
    }

    private function first(): Connection
    {
        return $this->manager()->getConnection();
    }

    // The admission lock first, as the fill takes it, so the claim waits where a real admission waits.
    private function admit(SlotClaim $claim): void
    {
        $slots = new BuildSlots($this->first());
        $slots->lockAdmission();
        $slots->claim(Branch::of($claim->project, $claim->task, null), $claim);
    }

    /**
     * @return list<SlotClaim>|'refused'
     */
    private function heldOrRefused(): array|string
    {
        try {
            return new SlotCurrentBuildClaims($this->second)->held();
        } catch (RetryableException) {
            return 'refused';
        } catch (DriverException $failure) {
            self::assertSame(self::LOCK_NOT_AVAILABLE, $failure->getSQLState(), $failure->getMessage());

            return 'refused';
        }
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function waitingBriefly(Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();
        $connection->executeStatement(match (true) {
            $platform instanceof SQLitePlatform => 'PRAGMA busy_timeout = 0',
            $platform instanceof PostgreSQLPlatform => "SET lock_timeout = '200ms'",
            default => 'SET SESSION innodb_lock_wait_timeout = 1',
        });
    }
}
