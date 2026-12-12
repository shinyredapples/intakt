<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\SlotCurrentBuildClaims;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[Group('persistence')]
#[CoversClass(SlotCurrentBuildClaims::class)]
#[CoversClass(BuildSlots::class)]
#[UsesClass(SlotClaim::class)]
#[UsesClass(Branch::class)]
final class SlotCurrentBuildClaimsTest extends TestCase
{
    private Connection $connection;

    private BuildSlots $slots;

    public function testEveryHeldClaimIsReadBackWithTheMomentItsBuildWasQueuedWith(): void
    {
        $first = new SlotClaim('alpha', 7, 1, new DateTimeImmutable('2026-12-12 07:00:00.123456 UTC'));
        $second = new SlotClaim('beta', 9, 2, new DateTimeImmutable('2026-12-12 07:30:00.000001 UTC'));
        $this->claim($first);
        $this->claim($second);

        $held = new SlotCurrentBuildClaims($this->slots)->held();

        self::assertEquals([$first, $second], $held);
        self::assertSame('1797058800.123456', $held[0]->claimedAt->format('U.u'));
    }

    public function testAFreeSlotAndASlotTakenBeforeClaimsKeptTheirMomentAreLeftOut(): void
    {
        $this->slots->open(1);
        $this->slots->open(2);
        $this->connection->insert('lane_task', ['id' => 20, 'project' => 'alpha', 'task' => 8]);
        $this->connection->executeStatement('UPDATE build_slot SET task = 20, project = ?, branch = ? WHERE number = 2', ['alpha', 'b8']);

        self::assertSame([], new SlotCurrentBuildClaims($this->slots)->held());
    }

    public function testTheReadLeavesNoTransactionOpen(): void
    {
        new SlotCurrentBuildClaims($this->slots)->held();

        self::assertSame(0, $this->connection->getTransactionNestingLevel());
    }

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE build_slot (number INTEGER PRIMARY KEY, task INTEGER, project TEXT, branch TEXT, on_expiring_room BOOLEAN NOT NULL DEFAULT 0, past_review_cap_start BLOB, past_review_cap_older_starts INTEGER, claimed_at INTEGER)');
        $this->connection->executeStatement('CREATE TABLE lane_task (id INTEGER PRIMARY KEY, project TEXT, task INTEGER)');
        $this->slots = new BuildSlots($this->connection);
    }

    private function claim(SlotClaim $claim): void
    {
        $this->slots->open($claim->slot);
        $this->connection->insert('lane_task', ['id' => $claim->slot * 10, 'project' => $claim->project, 'task' => $claim->task]);
        self::assertTrue($this->slots->claim(Branch::of($claim->project, $claim->task, null), $claim));
    }
}
