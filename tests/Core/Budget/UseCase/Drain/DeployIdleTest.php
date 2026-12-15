<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Intakt\Core\Budget\UseCase\Drain\DeployIdle;
use Intakt\Core\Build\Contract\RunningBuildClaims;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

#[CoversClass(DeployIdle::class)]
#[UsesClass(SlotClaim::class)]
final class DeployIdleTest extends TestCase
{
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

    public function testTheWaitReadsAgainUntilTheLastRunningBuildHasStopped(): void
    {
        $clock = new MockClock('2026-12-15T10:00:00Z');
        $idle = $this->deployIdle([$this->running()], [true, true, false], $clock);

        $idle->waitUntilIdle();

        self::assertEquals(new DateTimeImmutable('2026-12-15T10:00:02Z'), $clock->now());
    }

    public function testTheWaitOfAnIdleInstallEndsWithoutASleep(): void
    {
        $clock = new MockClock('2026-12-15T10:00:00Z');

        $this->deployIdle([$this->parked()], [false], $clock)->waitUntilIdle();

        self::assertEquals(new DateTimeImmutable('2026-12-15T10:00:00Z'), $clock->now());
    }

    public function testAHeldClaimsReadThatFailsEndsTheWaitWithItsFailure(): void
    {
        $claims = self::createStub(CurrentBuildClaims::class);
        $claims->method('held')->willThrowException(self::createStub(TableNotFoundException::class));
        $running = self::createStub(RunningBuildClaims::class);

        $this->expectException(TableNotFoundException::class);

        new DeployIdle($claims, $running, new MockClock())->waitUntilIdle();
    }

    public function testARunningCheckThatFailsEndsTheWaitWithItsFailure(): void
    {
        $claims = self::createStub(CurrentBuildClaims::class);
        $claims->method('held')->willReturn([$this->running()]);
        $running = self::createStub(RunningBuildClaims::class);
        $failure = new RuntimeException('lock store unreadable');
        $running->method('isRunning')->willThrowException($failure);

        $this->expectExceptionObject($failure);

        new DeployIdle($claims, $running, new MockClock())->waitUntilIdle();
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

        new DeployIdle($claims, $running, new MockClock())->waitUntilIdle();
    }

    /**
     * @param list<SlotClaim> $held
     * @param list<bool>      $answers
     */
    private function deployIdle(array $held, array $answers, MockClock $clock = new MockClock()): DeployIdle
    {
        $claims = self::createStub(CurrentBuildClaims::class);
        $claims->method('held')->willReturn($held);
        $running = self::createStub(RunningBuildClaims::class);
        $running->method('isRunning')->willReturnOnConsecutiveCalls(...$answers);

        return new DeployIdle($claims, $running, $clock);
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
