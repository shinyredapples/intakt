<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
use Intakt\Core\Budget\UseCase\Drain\DeployIdle;
use Intakt\Core\Budget\UseCase\Drain\DeployStop;
use Intakt\Core\Budget\UseCase\Drain\Outstanding;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\FinishedBuildClaims;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Review\Contract\RoundsInProgress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

#[CoversClass(DeployIdle::class)]
#[CoversClass(Outstanding::class)]
#[CoversClass(DeployStop::class)]
#[UsesClass(SlotClaim::class)]
#[UsesClass(BuildClaimedTask::class)]
final class DeployIdleTest extends TestCase
{
    private MockClock $clock;

    private DeployStop $stop;

    private BufferedOutput $output;

    public function testAHeldClaimWhoseBuildHasNotFinishedIsOutstanding(): void
    {
        $idle = $this->idle([$this->claim()], [false], 0);

        self::assertEquals(new Outstanding(1, 0), $idle->outstanding());
    }

    public function testAHeldClaimWhoseBuildFinishedLeavesTheInstallIdle(): void
    {
        $idle = $this->idle([$this->claim()], [true], 0);

        self::assertTrue($idle->outstanding()->isIdle());
    }

    public function testAReviewRoundInProgressIsOutstanding(): void
    {
        $idle = $this->idle([], [], 1);

        self::assertEquals(new Outstanding(0, 1), $idle->outstanding());
    }

    public function testTheWaitEndsOnceTheLastBuildHasFinished(): void
    {
        $idle = $this->idle([$this->claim()], [false, false, true], 0);

        self::assertNull($idle->waitUntil($this->clock->now()->modify('+1 hour'), $this->io()));
        self::assertSame("Waiting for 1 build(s) and 0 review round(s) to end.\n", $this->output->fetch());
        self::assertEquals(new DateTimeImmutable('2026-12-12 08:00:04'), $this->clock->now());
    }

    public function testTheWaitRunsOutOfTimeAtItsDeadlineAndNotBefore(): void
    {
        $idle = $this->idle([$this->claim()], array_fill(0, 10, false), 0);
        $deadline = $this->clock->now()->modify('+5 seconds');

        self::assertSame(DeployEnd::OutOfTime, $idle->waitUntil($deadline, $this->io()));
        self::assertEquals($deadline, $this->clock->now());
    }

    public function testAStopRequestedBeforeTheWaitEndsItAsStopped(): void
    {
        $idle = $this->idle([$this->claim()], [false], 0);
        $this->stop->request(15);
        $this->stop->request(2);

        self::assertSame(DeployEnd::Stopped, $idle->waitUntil($this->clock->now()->modify('+1 hour'), $this->io()));
        self::assertSame(15, $this->stop->signal());
    }

    public function testTheDeadlineReachedWhileTheIdleReadRanWinsOverTheIdleInstall(): void
    {
        $deadline = $this->clock->now()->modify('+5 seconds');
        $idle = $this->idleAfterTheRead(function () use ($deadline): void {
            $this->clock->modify($deadline->format('Y-m-d H:i:s'));
        });

        self::assertSame(DeployEnd::OutOfTime, $idle->waitUntil($deadline, $this->io()));
    }

    public function testAStopRequestedWhileTheIdleReadRanWinsOverTheIdleInstall(): void
    {
        $idle = $this->idleAfterTheRead(function (): void {
            $this->stop->request(15);
        });

        self::assertSame(DeployEnd::Stopped, $idle->waitUntil($this->clock->now()->modify('+1 hour'), $this->io()));
    }

    public function testAResetForgetsTheStopRequest(): void
    {
        $this->stop->request(15);

        $this->stop->reset();

        self::assertNull($this->stop->signal());
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-12 08:00:00');
        $this->stop = new DeployStop();
        $this->output = new BufferedOutput();
    }

    private function claim(): SlotClaim
    {
        return new SlotClaim('alpha', 7, 1, new DateTimeImmutable('2026-12-12 07:00:00.123456'));
    }

    /**
     * @param list<SlotClaim> $claims
     * @param list<bool>      $finished
     */
    private function idle(array $claims, array $finished, int $rounds): DeployIdle
    {
        $current = self::createStub(CurrentBuildClaims::class);
        $current->method('held')->willReturn($claims);
        $marks = self::createStub(FinishedBuildClaims::class);
        $marks->method('finished')->willReturnOnConsecutiveCalls(...$finished);
        $inProgress = self::createStub(RoundsInProgress::class);
        $inProgress->method('count')->willReturn($rounds);

        return new DeployIdle($current, $marks, $inProgress, $this->clock, $this->stop);
    }

    // Run inside the finished-mark read, because that is the moment the database answers while time passes; the read still reports an idle install.
    private function idleAfterTheRead(Closure $duringTheRead): DeployIdle
    {
        $current = self::createStub(CurrentBuildClaims::class);
        $current->method('held')->willReturn([$this->claim()]);
        $marks = self::createStub(FinishedBuildClaims::class);
        $marks->method('finished')->willReturnCallback(static function () use ($duringTheRead): bool {
            $duringTheRead();

            return true;
        });
        $inProgress = self::createStub(RoundsInProgress::class);
        $inProgress->method('count')->willReturn(0);

        return new DeployIdle($current, $marks, $inProgress, $this->clock, $this->stop);
    }

    private function io(): SymfonyStyle
    {
        return new SymfonyStyle(new ArrayInput([]), $this->output);
    }
}
