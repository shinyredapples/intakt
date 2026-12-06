<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\AdmitToReviewLane;

use Doctrine\DBAL\Exception as DatabaseFailure;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedAtHead;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\AdmitToReviewLane;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(AdmitToReviewLane::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewAdmission::class)]
#[UsesClass(LookAtQueuedHead::class)]
#[UsesClass(LookedAtHead::class)]
#[UsesClass(HeadLook::class)]
#[UsesClass(CiState::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
final class AdmitToReviewLaneOnSqliteTest extends KernelTestCase
{
    private MockClock $clock;

    public function testAFailedSecondTakeLeavesTheFirstTakenHeadQueued(): void
    {
        $this->refuseWritesOfBeta('DELETE');

        $this->admitFailing(CiRunState::Succeeded, 2);

        self::assertNotNull($this->heads()->queued('alpha', new ChangeId('1')));
    }

    public function testAFailedLookAgainTimeOfAWaitingHeadLeavesTheTakenHeadQueued(): void
    {
        $this->refuseWritesOfBeta('UPDATE OF look_again_at');

        $this->admitFailing(CiRunState::Unfinished, 1);

        self::assertNotNull($this->heads()->queued('alpha', new ChangeId('1')));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        $manager = $this->manager();
        if (!$manager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('The trigger that refuses the write is written in SQLite.');
        }

        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
        $head = new CommitId(str_repeat('1', 40));
        $this->heads()->queue(new PushedHead('alpha', new ChangeId('1'), $head), $this->clock->now());
        $this->clock->sleep(1);
        $this->heads()->queue(new PushedHead('beta', new ChangeId('2'), $head), $this->clock->now());
    }

    private function refuseWritesOfBeta(string $operation): void
    {
        $this->manager()->getConnection()->executeStatement(sprintf("CREATE TRIGGER refuse_beta BEFORE %s ON review_lane_head WHEN OLD.change_id = '2' BEGIN SELECT RAISE(ABORT, 'refused'); END", $operation));
    }

    private function admitFailing(CiRunState $betaRuns, int $freeSlots): void
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(fn (string $project, CommitId $head): CiState => new CiState($head, [
            new CiRun(new CiRunOrigin('checks', 'push', null), 'alpha' === $project ? CiRunState::Succeeded : $betaRuns, $this->clock->now()),
        ]));
        $admit = new AdmitToReviewLane(new LookAtQueuedHead($forge, $this->heads(), $this->clock, new NullLogger()), $this->heads(), $this->clock, new LockFactory(new InMemoryStore()));

        try {
            $admit($freeSlots);
            self::fail('The refused write should fail the admission.');
        } catch (DatabaseFailure $refused) {
            self::assertStringContainsString('refused', $refused->getMessage());
        }
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
