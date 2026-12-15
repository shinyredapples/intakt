<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Core\Budget\UseCase\Drain\DeployIdle;
use Intakt\Core\Budget\UseCase\Drain\IdleWaitEnd;
use Intakt\Core\Build\Contract\RunningBuildClaims;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(DeployIdle::class)]
#[CoversClass(IdleWaitEnd::class)]
#[UsesClass(SlotClaim::class)]
#[UsesClass(DeployReviewAdmissionMark::class)]
#[UsesClass(DeployOwnership::class)]
#[UsesClass(OwnerHolds::class)]
#[UsesClass(SharedHold::class)]
final class DeployIdleTest extends KernelTestCase
{
    private const int SECONDS = 60;

    private MockClock $clock;

    private LockFactory $locks;

    private DeployReviewAdmissionMark $admission;

    private string $directory;

    public function testAnInstallWithNoHeldClaimIsIdle(): void
    {
        self::assertTrue($this->deployIdle([], [])->isIdle());
    }

    public function testAHeldClaimWhoseBuildIsNotRunningCountsAsIdle(): void
    {
        self::assertTrue($this->deployIdle([$this->parked()], [false])->isIdle());
    }

    public function testAHeldClaimWhoseBuildRunsKeepsTheInstallBusy(): void
    {
        self::assertFalse($this->deployIdle([$this->parked(), $this->running()], [false, true])->isIdle());
    }

    public function testTheWaitReadsAgainUntilTheLastRunningBuildHasStoppedAndThenClosesReviewAdmission(): void
    {
        $idle = $this->deployIdle([$this->running()], [true, true, false]);

        $end = $idle->closeReviewAdmissionOnceIdle(self::SECONDS, $this->noStop());

        self::assertSame(IdleWaitEnd::Idle, $end);
        self::assertEquals(new DateTimeImmutable('2026-12-15T10:00:02Z'), $this->clock->now());
        self::assertTrue($this->admission->closedByADeploy());
    }

    public function testTheWaitOfAnIdleInstallEndsWithoutASleep(): void
    {
        $end = $this->deployIdle([$this->parked()], [false])->closeReviewAdmissionOnceIdle(self::SECONDS, $this->noStop());

        self::assertSame(IdleWaitEnd::Idle, $end);
        self::assertEquals(new DateTimeImmutable('2026-12-15T10:00:00Z'), $this->clock->now());
    }

    public function testTheWaitEndsAtItsDeadlineWhileABuildStillRuns(): void
    {
        $end = $this->deployIdle([$this->running()], [true, true, true])->closeReviewAdmissionOnceIdle(2, $this->noStop());

        self::assertSame(IdleWaitEnd::DeadlinePassed, $end);
        self::assertEquals(new DateTimeImmutable('2026-12-15T10:00:02Z'), $this->clock->now());
        self::assertFalse($this->admission->closedByADeploy());
    }

    public function testADeadlineReachedDuringTheIdleReadWinsOverIdleAndLeavesReviewAdmissionOpen(): void
    {
        $claims = self::createStub(CurrentBuildClaims::class);
        $claims->method('held')->willReturnCallback(function (): array {
            $this->clock->sleep(self::SECONDS);

            return [];
        });

        $end = $this->idleOver($claims, self::createStub(RunningBuildClaims::class))->closeReviewAdmissionOnceIdle(self::SECONDS, $this->noStop());

        self::assertSame(IdleWaitEnd::DeadlinePassed, $end);
        self::assertFalse($this->admission->closedByADeploy());
    }

    public function testAStopAskedDuringTheIdleReadWinsOverIdleAndLeavesReviewAdmissionOpen(): void
    {
        $stopped = false;
        $claims = self::createStub(CurrentBuildClaims::class);
        $claims->method('held')->willReturnCallback(static function () use (&$stopped): array {
            $stopped = true;

            return [];
        });

        $end = $this->idleOver($claims, self::createStub(RunningBuildClaims::class))->closeReviewAdmissionOnceIdle(
            self::SECONDS,
            static function () use (&$stopped): bool {
                return $stopped;
            },
        );

        self::assertSame(IdleWaitEnd::Stopped, $end);
        self::assertEquals(new DateTimeImmutable('2026-12-15T10:00:00Z'), $this->clock->now());
        self::assertFalse($this->admission->closedByADeploy());
    }

    public function testADeadlineReachedWhileTheMarkReadsTheDrainWinsOverIdleAndLeavesReviewAdmissionOpen(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $now = $this->clock->now();
        $wall = self::createStub(ClockInterface::class);
        $wall->method('now')->willReturnCallback(function () use ($now): DateTimeImmutable {
            $this->clock->sleep(self::SECONDS);

            return $now;
        });
        $this->admission = $this->markOver(new OwnerHolds($connection, $wall));

        $end = $this->deployIdle([], [])->closeReviewAdmissionOnceIdle(self::SECONDS, $this->noStop());

        self::assertSame(IdleWaitEnd::DeadlinePassed, $end);
        self::assertFileDoesNotExist($this->directory.'/review-admission-closed');
    }

    public function testAMarkAnEarlierDeployLeftIsRemovedWhenTheWaitStarts(): void
    {
        new Filesystem()->dumpFile($this->directory.'/review-admission-closed', 'an earlier deploy\'s drain');

        $end = $this->deployIdle([$this->running()], [true])->closeReviewAdmissionOnceIdle(0, $this->noStop());

        self::assertSame(IdleWaitEnd::DeadlinePassed, $end);
        self::assertFileDoesNotExist($this->directory.'/review-admission-closed');
    }

    public function testARoundStartHoldingItsLockKeepsTheDeployFromClosingAdmissionUntilTheDeadline(): void
    {
        $roundStart = $this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK);
        self::assertTrue($roundStart->acquire(false));

        $end = $this->deployIdle([], [])->closeReviewAdmissionOnceIdle(3, $this->noStop());

        self::assertSame(IdleWaitEnd::DeadlinePassed, $end);
        self::assertEquals(new DateTimeImmutable('2026-12-15T10:00:03Z'), $this->clock->now());
        self::assertFalse($this->admission->closedByADeploy());
    }

    public function testAHeldClaimsReadThatFailsEndsTheWaitWithItsFailureAndGivesTheRoundStartLockBack(): void
    {
        $claims = self::createStub(CurrentBuildClaims::class);
        $claims->method('held')->willThrowException(self::createStub(TableNotFoundException::class));
        $failed = false;

        try {
            (void) $this->idleOver($claims, self::createStub(RunningBuildClaims::class))->closeReviewAdmissionOnceIdle(self::SECONDS, $this->noStop());
        } catch (TableNotFoundException) {
            $failed = true;
        }

        self::assertTrue($failed);
        self::assertTrue($this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK)->acquire(false));
        self::assertFalse($this->admission->closedByADeploy());
    }

    public function testARunningCheckThatFailsEndsTheWaitWithItsFailure(): void
    {
        $claims = self::createStub(CurrentBuildClaims::class);
        $claims->method('held')->willReturn([$this->running()]);
        $running = self::createStub(RunningBuildClaims::class);
        $failure = new RuntimeException('lock store unreadable');
        $running->method('isRunning')->willThrowException($failure);

        $this->expectExceptionObject($failure);

        (void) $this->idleOver($claims, $running)->closeReviewAdmissionOnceIdle(self::SECONDS, $this->noStop());
    }

    public function testALaterClaimsFailingCheckEndsTheWaitWhileAnEarlierBuildStillRuns(): void
    {
        $claims = self::createStub(CurrentBuildClaims::class);
        $claims->method('held')->willReturn([$this->running(), $this->parked()]);
        $running = self::createStub(RunningBuildClaims::class);
        $failure = new RuntimeException('lock store unreadable');
        $running->method('isRunning')->willReturnCallback(
            static fn (SlotClaim $claim): bool => 'beta' === $claim->project ? true : throw $failure,
        );

        $this->expectExceptionObject($failure);

        (void) $this->idleOver($claims, $running)->closeReviewAdmissionOnceIdle(self::SECONDS, $this->noStop());
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $wall = new MockClock('2026-12-15T10:00:00Z');
        $holds = new OwnerHolds($connection, $wall);
        $holds->place(SharedHold::Drain, $wall->now()->modify('+2 hours'));
        $this->directory = sys_get_temp_dir().'/intakt-deploy-idle-'.bin2hex(random_bytes(6));
        $this->clock = new MockClock('2026-12-15T10:00:00Z');
        $this->admission = $this->markOver($holds);
        $this->locks = new LockFactory(new InMemoryStore());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    /**
     * @param list<SlotClaim> $held
     * @param list<bool>      $answers
     */
    private function deployIdle(array $held, array $answers): DeployIdle
    {
        $claims = self::createStub(CurrentBuildClaims::class);
        $claims->method('held')->willReturn($held);
        $running = self::createStub(RunningBuildClaims::class);
        $running->method('isRunning')->willReturnOnConsecutiveCalls(...$answers);

        return $this->idleOver($claims, $running);
    }

    private function idleOver(CurrentBuildClaims $claims, RunningBuildClaims $running): DeployIdle
    {
        return new DeployIdle($claims, $running, $this->locks, $this->admission, $this->clock);
    }

    private function markOver(OwnerHolds $holds): DeployReviewAdmissionMark
    {
        return new DeployReviewAdmissionMark($this->directory, $holds, new DeployOwnership($this->directory, $this->clock));
    }

    /**
     * @return Closure(): bool
     */
    private function noStop(): Closure
    {
        return static fn (): bool => false;
    }

    private function parked(): SlotClaim
    {
        return new SlotClaim('alpha', 7, 1, new DateTimeImmutable('2026-12-15T09:00:00.123456Z'));
    }

    private function running(): SlotClaim
    {
        return new SlotClaim('beta', 8, 2, new DateTimeImmutable('2026-12-15T09:30:00.654321Z'));
    }
}
