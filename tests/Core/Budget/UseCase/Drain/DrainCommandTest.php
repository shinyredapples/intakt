<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\DeployDrain;
use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\DrainCommand;
use Intakt\Core\Lanes\Contract\ActiveBuilds;
use Intakt\Core\Review\Contract\ActiveReviews;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(DrainCommand::class)]
#[CoversClass(DeployProcesses::class)]
#[UsesClass(DeployDrain::class)]
final class DrainCommandTest extends TestCase
{
    public function testAPlainDrainStartsNoWaitAndRunsNothing(): void
    {
        $controls = $this->createMock(OwnerControls::class);
        $controls->expects(self::once())->method('drain')->willReturn(true);
        $controls->expects(self::never())->method('drainForDeploy');

        $tester = $this->tester($controls, 0, 0);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    public function testACommandWithoutWaitIsRefusedAndRunsNothing(): void
    {
        $controls = $this->createMock(OwnerControls::class);
        $controls->expects(self::never())->method('drain');
        $controls->expects(self::never())->method('drainForDeploy');

        $tester = $this->tester($controls, 0, 0);

        self::assertSame(Command::FAILURE, $tester->execute(['program' => ['true']]));
        self::assertStringContainsString('add --wait', $tester->getDisplay());
    }

    public function testTheCommandRunsOnlyOnceNothingRunsAndTheDeploysDrainEndsAfterIt(): void
    {
        $order = [];
        $drain = $this->drainOf(7);
        $controls = $this->createMock(OwnerControls::class);
        $controls->method('drainForDeploy')->willReturn($drain);
        $controls->expects(self::once())->method('endDeploy')->with($drain)->willReturnCallback(static function () use (&$order): void {
            $order[] = 'ended';
        });
        $builds = self::createStub(ActiveBuilds::class);
        $builds->method('count')->willReturnCallback(static function () use (&$order): int {
            $order[] = 'looked';

            return count($order) < 3 ? 1 : 0;
        });
        $clock = new MockClock('2026-12-08 10:00:00 UTC');

        $tester = new CommandTester($this->command(new DrainCommand($controls, $builds, $this->idleReviews(), $clock)));
        $status = $tester->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'echo "deployed";']]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(['looked', 'looked', 'looked', 'ended'], $order);
        self::assertStringContainsString('deployed', $tester->getDisplay());
        self::assertSame('2026-12-08 10:00:10', $clock->now()->format('Y-m-d H:i:s'));
    }

    public function testTheDeploysDrainEndsByItselfAfterTheLongestWaitAndRun(): void
    {
        $controls = $this->createMock(OwnerControls::class);
        $controls->expects(self::once())->method('drainForDeploy')->with(DrainCommand::WAIT_SECONDS + DrainCommand::PROGRAM_SECONDS)->willReturn($this->drainOf(1));

        $this->tester($controls, 0, 0)->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'exit(0);']]);
    }

    public function testASecondDeployWhileAnotherDeploysDrainStandsRunsNothing(): void
    {
        $controls = $this->createMock(OwnerControls::class);
        $controls->method('drainForDeploy')->willReturn(null);
        $controls->expects(self::never())->method('endDeploy');
        $marker = $this->marker();

        $tester = $this->tester($controls, 0, 0);
        $status = $tester->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'touch($argv[1]);', $marker]]);

        self::assertSame(Command::FAILURE, $status);
        self::assertFileDoesNotExist($marker);
        self::assertStringContainsString('Another deploy', $tester->getDisplay());
    }

    public function testACommandWhoseDrainEndedWhileItWaitedRunsNothing(): void
    {
        $controls = self::createStub(OwnerControls::class);
        $controls->method('drainForDeploy')->willReturn($this->drainOf(1, new DateTimeImmutable('2026-12-08T10:00:05Z')));
        $builds = self::createStub(ActiveBuilds::class);
        $builds->method('count')->willReturnOnConsecutiveCalls(1, 0);
        $marker = $this->marker();

        $tester = new CommandTester($this->command(new DrainCommand($controls, $builds, $this->idleReviews(), new MockClock('2026-12-08 10:00:00 UTC'))));
        $status = $tester->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'touch($argv[1]);', $marker]]);

        self::assertSame(Command::FAILURE, $status);
        self::assertFileDoesNotExist($marker);
        self::assertStringContainsString('drain has ended', $tester->getDisplay());
    }

    public function testACommandRunningPastTheTimeLeftOfItsDrainIsStopped(): void
    {
        $controls = self::createStub(OwnerControls::class);
        $controls->method('drainForDeploy')->willReturn($this->drainOf(1, new DateTimeImmutable('2026-12-08T10:00:01Z')));

        $tester = $this->tester($controls, 0, 0);
        $status = $tester->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'sleep(5);']]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('past the time left of its drain (1 s)', $tester->getDisplay());
    }

    public function testATimedOutCommandStopsTheProcessesItStartedBeforeItsDrainEnds(): void
    {
        $controls = self::createStub(OwnerControls::class);
        $controls->method('drainForDeploy')->willReturn($this->drainOf(1, new DateTimeImmutable('2026-12-08T10:00:01Z')));
        $marker = $this->marker();

        $tester = $this->tester($controls, 0, 0);
        $status = $tester->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'if (0 === pcntl_fork()) { sleep(2); touch($argv[1]); exit; } sleep(10);', $marker]]);
        usleep(2_500_000);

        self::assertSame(Command::FAILURE, $status);
        self::assertFileDoesNotExist($marker);
    }

    public function testATimedOutCommandStopsAProcessThatStartedItsOwnSession(): void
    {
        $this->assertNothingOutlives('posix_setsid(); sleep(2); touch($argv[1]);', 'sleep(10);', new DateTimeImmutable('2026-12-08T10:00:01Z'));
    }

    public function testACommandThatEndsStopsTheBackgroundProcessItLeft(): void
    {
        $this->assertNothingOutlives('sleep(2); touch($argv[1]);', '', new DateTimeImmutable('2026-12-08T12:00:00Z'));
    }

    public function testACommandThatEndsStopsAProcessItLeftInItsOwnSession(): void
    {
        $this->assertNothingOutlives('posix_setsid(); sleep(2); touch($argv[1]);', '', new DateTimeImmutable('2026-12-08T12:00:00Z'));
    }

    public function testAReviewStillRunningKeepsTheWaitGoing(): void
    {
        $controls = self::createStub(OwnerControls::class);
        $controls->method('drain')->willReturn(true);
        $reviews = self::createStub(ActiveReviews::class);
        $reviews->method('count')->willReturnOnConsecutiveCalls(2, 1, 0);
        $clock = new MockClock('2026-12-08 10:00:00 UTC');

        $tester = new CommandTester($this->command(new DrainCommand($controls, self::createStub(ActiveBuilds::class), $reviews, $clock)));
        $tester->execute(['--wait' => true]);

        self::assertSame('2026-12-08 10:00:10', $clock->now()->format('Y-m-d H:i:s'));
    }

    public function testAWaitStillBusyAfterAnHourRunsNothingAndEndsTheDeploysDrain(): void
    {
        $controls = $this->createMock(OwnerControls::class);
        $controls->method('drainForDeploy')->willReturn($this->drainOf(1));
        $controls->expects(self::once())->method('endDeploy');
        $marker = $this->marker();

        $tester = $this->tester($controls, 1, 0);
        $status = $tester->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'touch($argv[1]);', $marker]]);

        self::assertSame(Command::FAILURE, $status);
        self::assertFileDoesNotExist($marker);
        self::assertStringContainsString('Still not idle after an hour', $tester->getDisplay());
    }

    public function testAnInstallIdleAtTheHourStillRunsTheCommand(): void
    {
        self::assertSame(Command::SUCCESS, $this->deployBusyFor(intdiv(DrainCommand::WAIT_SECONDS, DrainCommand::POLL_SECONDS)));
    }

    public function testAnInstallStillBusyAtTheHourRunsNothing(): void
    {
        self::assertSame(Command::FAILURE, $this->deployBusyFor(intdiv(DrainCommand::WAIT_SECONDS, DrainCommand::POLL_SECONDS) + 1));
    }

    public function testAFailingCommandReturnsItsStatusAfterTheDeploysDrainEnded(): void
    {
        $controls = $this->createMock(OwnerControls::class);
        $controls->method('drainForDeploy')->willReturn($this->drainOf(1));
        $controls->expects(self::once())->method('endDeploy');

        $tester = $this->tester($controls, 0, 0);

        self::assertSame(3, $tester->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'exit(3);']]));
    }

    public function testADeployNeverEndsTheOwnersDrain(): void
    {
        $controls = $this->createMock(OwnerControls::class);
        $controls->method('drainForDeploy')->willReturn($this->drainOf(1));
        $controls->expects(self::never())->method('drain');
        $controls->expects(self::never())->method('undrain');

        $tester = $this->tester($controls, 0, 0);

        self::assertSame(Command::SUCCESS, $tester->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'exit(0);']]));
    }

    private function tester(OwnerControls $controls, int $builds, int $reviews): CommandTester
    {
        $active = self::createStub(ActiveBuilds::class);
        $active->method('count')->willReturn($builds);
        $running = self::createStub(ActiveReviews::class);
        $running->method('count')->willReturn($reviews);

        return new CommandTester($this->command(new DrainCommand($controls, $active, $running, new MockClock('2026-12-08 10:00:00 UTC'))));
    }

    private function deployBusyFor(int $looks): int
    {
        $controls = self::createStub(OwnerControls::class);
        $controls->method('drainForDeploy')->willReturn($this->drainOf(1));
        $builds = self::createStub(ActiveBuilds::class);
        $builds->method('count')->willReturnOnConsecutiveCalls(...[...array_fill(0, $looks, 1), 0]);
        $tester = new CommandTester($this->command(new DrainCommand($controls, $builds, $this->idleReviews(), new MockClock('2026-12-08 10:00:00 UTC'))));

        return $tester->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'exit(0);']]);
    }

    private function drainOf(int $position, DateTimeImmutable $until = new DateTimeImmutable('2026-12-08T12:00:00Z')): DeployDrain
    {
        return new DeployDrain($position, $until, new LockFactory(new InMemoryStore())->createLock('deploy'));
    }

    // The deploy's drain ends, and its lock is released, once the command returns, so a process the command started must be gone by then, whether it touches its marker later or not.
    private function assertNothingOutlives(string $child, string $parent, DateTimeImmutable $until): void
    {
        $controls = $this->createMock(OwnerControls::class);
        $controls->method('drainForDeploy')->willReturn($this->drainOf(1, $until));
        $controls->expects(self::once())->method('endDeploy');
        $marker = $this->marker();
        $program = 'if (0 === pcntl_fork()) { fclose(STDOUT); fclose(STDERR); '.$child.' exit; } '.$parent;

        $this->tester($controls, 0, 0)->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', $program, $marker]]);
        usleep(2_500_000);

        self::assertFileDoesNotExist($marker);
    }

    private function marker(): string
    {
        return sys_get_temp_dir().'/intakt-drain-'.bin2hex(random_bytes(4));
    }

    private function idleReviews(): ActiveReviews
    {
        return self::createStub(ActiveReviews::class);
    }

    private function command(DrainCommand $drain): Command
    {
        return new Command('intakt:drain')->setCode($drain);
    }
}
