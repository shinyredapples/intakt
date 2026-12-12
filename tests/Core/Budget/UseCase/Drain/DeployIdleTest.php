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
use Intakt\Core\Build\Contract\ClosedBuildStarts;
use Intakt\Core\Build\Contract\RunningBuilds;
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
#[UsesClass(ClosedBuildStarts::class)]
final class DeployIdleTest extends TestCase
{
    private MockClock $clock;

    private DeployStop $stop;

    private BufferedOutput $output;

    public function testAHeldClaimWhoseBuildRunsIsOutstanding(): void
    {
        $idle = $this->idle([$this->claim()], [true], 0);

        self::assertEquals(new Outstanding(1, 0), $idle->countBy($this->clock->now()->modify('+1 hour')));
    }

    public function testAHeldClaimWithoutARunningBuildLeavesTheInstallIdle(): void
    {
        $idle = $this->idle([$this->claim()], [false], 0);

        self::assertEquals(new Outstanding(0, 0), $idle->countBy($this->clock->now()->modify('+1 hour')));
    }

    public function testAReviewRoundInProgressIsOutstanding(): void
    {
        $idle = $this->idle([], [false], 1);

        self::assertEquals(new Outstanding(0, 1), $idle->countBy($this->clock->now()->modify('+1 hour')));
    }

    public function testTheBuildStartsOfTheHeldClaimsAreClosed(): void
    {
        $asked = [];
        $starts = self::createStub(RunningBuilds::class);
        $starts->method('closeIdle')->willReturnCallback(static function (array $claims) use (&$asked): ClosedBuildStarts {
            $asked = $claims;

            return new ClosedBuildStarts(0, []);
        });
        $current = self::createStub(CurrentBuildClaims::class);
        $current->method('held')->willReturn([$this->claim()]);

        new DeployIdle($current, $starts, self::createStub(RoundsInProgress::class), $this->clock, $this->stop)->closeBuildStarts();

        self::assertEquals([new BuildClaimedTask('alpha', 7, 1, new DateTimeImmutable('2026-12-12 07:00:00.123456'))], $asked);
    }

    public function testTheWaitEndsOnceTheLastBuildHasFinished(): void
    {
        $idle = $this->idle([$this->claim()], [true, true, false], 0);

        self::assertNull($idle->waitUntil($this->clock->now()->modify('+1 hour'), $this->io()));
        self::assertSame("Waiting for 1 build(s) and 0 review round(s) to end.\n", $this->output->fetch());
        self::assertEquals(new DateTimeImmutable('2026-12-12 08:00:04'), $this->clock->now());
    }

    public function testTheWaitRunsOutOfTimeAtItsDeadlineAndNotBefore(): void
    {
        $idle = $this->idle([$this->claim()], array_fill(0, 10, true), 0);
        $deadline = $this->clock->now()->modify('+5 seconds');

        self::assertSame(DeployEnd::OutOfTime, $idle->waitUntil($deadline, $this->io()));
        self::assertEquals($deadline, $this->clock->now());
    }

    public function testADeadlinePassedWhileTheIdleReadRanEndsTheWaitOutOfTime(): void
    {
        $idle = $this->idleReading(function (): int {
            $this->clock->sleep(2);

            return 0;
        });

        self::assertSame(DeployEnd::OutOfTime, $idle->waitUntil($this->clock->now()->modify('+1 second'), $this->io()));
    }

    public function testAStopRequestedWhileTheIdleReadRanEndsTheWaitAsStopped(): void
    {
        $idle = $this->idleReading(function (): int {
            $this->stop->request(15);

            return 0;
        });

        self::assertSame(DeployEnd::Stopped, $idle->waitUntil($this->clock->now()->modify('+1 hour'), $this->io()));
    }

    public function testADeadlinePassedWhileTheLastCountRanWinsOverItsIdleAnswer(): void
    {
        $idle = $this->idleReading(function (): int {
            $this->clock->sleep(2);

            return 0;
        });

        self::assertSame(DeployEnd::OutOfTime, $idle->countBy($this->clock->now()->modify('+1 second')));
    }

    public function testAStopRequestedWhileTheLastCountRanWinsOverItsIdleAnswer(): void
    {
        $idle = $this->idleReading(function (): int {
            $this->stop->request(15);

            return 0;
        });

        self::assertSame(DeployEnd::Stopped, $idle->countBy($this->clock->now()->modify('+1 hour')));
    }

    public function testTheLastCountOfAnIdleInstallBeforeItsDeadlineAndWithoutAStopIsIdle(): void
    {
        $idle = $this->idleReading(static fn (): int => 0);

        self::assertEquals(new Outstanding(0, 0), $idle->countBy($this->clock->now()->modify('+1 second')));
    }

    public function testAStopRequestedBeforeTheWaitEndsItAsStopped(): void
    {
        $idle = $this->idle([$this->claim()], [false], 0);
        $this->stop->request(15);
        $this->stop->request(2);

        self::assertSame(DeployEnd::Stopped, $idle->waitUntil($this->clock->now()->modify('+1 hour'), $this->io()));
        self::assertSame(15, $this->stop->signal());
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
     * @param list<bool>      $running
     */
    private function idle(array $claims, array $running, int $rounds): DeployIdle
    {
        $current = self::createStub(CurrentBuildClaims::class);
        $current->method('held')->willReturn($claims);
        $starts = self::createStub(RunningBuilds::class);
        $starts->method('closeIdle')->willReturnOnConsecutiveCalls(...array_map(static fn (bool $runs): ClosedBuildStarts => new ClosedBuildStarts($runs ? 1 : 0, []), $running));
        $inProgress = self::createStub(RoundsInProgress::class);
        $inProgress->method('count')->willReturn($rounds);

        return new DeployIdle($current, $starts, $inProgress, $this->clock, $this->stop);
    }

    // An idle install whose round count runs the given read, so the test acts while the database answers.
    /**
     * @param Closure(): int $read
     */
    private function idleReading(Closure $read): DeployIdle
    {
        $current = self::createStub(CurrentBuildClaims::class);
        $current->method('held')->willReturn([]);
        $starts = self::createStub(RunningBuilds::class);
        $starts->method('closeIdle')->willReturn(new ClosedBuildStarts(0, []));
        $inProgress = self::createStub(RoundsInProgress::class);
        $inProgress->method('count')->willReturnCallback($read);

        return new DeployIdle($current, $starts, $inProgress, $this->clock, $this->stop);
    }

    private function io(): SymfonyStyle
    {
        return new SymfonyStyle(new ArrayInput([]), $this->output);
    }
}
