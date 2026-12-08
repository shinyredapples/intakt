<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Budget\UseCase\Drain\DrainCommand;
use Intakt\Core\Lanes\Contract\ActiveBuilds;
use Intakt\Core\Review\Contract\ActiveReviews;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(DrainCommand::class)]
final class DrainCommandTest extends TestCase
{
    public function testAPlainDrainStartsNoWaitAndRunsNothing(): void
    {
        $controls = $this->createMock(OwnerControls::class);
        $controls->expects(self::once())->method('drain')->willReturn(true);
        $controls->expects(self::never())->method('undrain');

        $tester = $this->tester($controls, 0, 0);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    public function testACommandWithoutWaitIsRefusedAndRunsNothing(): void
    {
        $controls = $this->createMock(OwnerControls::class);
        $controls->expects(self::never())->method('drain');

        $tester = $this->tester($controls, 0, 0);

        self::assertSame(Command::FAILURE, $tester->execute(['program' => ['true']]));
        self::assertStringContainsString('add --wait', $tester->getDisplay());
    }

    public function testTheCommandRunsOnlyOnceNothingRunsAndTheDrainEndsAfterIt(): void
    {
        $order = [];
        $controls = $this->createMock(OwnerControls::class);
        $controls->method('drain')->willReturn(true);
        $controls->expects(self::once())->method('undrain')->willReturnCallback(static function () use (&$order): void {
            $order[] = 'undrained';
        });
        $builds = $this->createStub(ActiveBuilds::class);
        $builds->method('count')->willReturnCallback(static function () use (&$order): int {
            $order[] = 'looked';

            return count($order) < 3 ? 1 : 0;
        });
        $clock = new MockClock('2026-12-08 10:00:00 UTC');

        $tester = new CommandTester($this->command(new DrainCommand($controls, $builds, $this->idleReviews(), $clock)));
        $status = $tester->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'echo "deployed";']]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(['looked', 'looked', 'looked', 'undrained'], $order);
        self::assertStringContainsString('deployed', $tester->getDisplay());
        self::assertSame('2026-12-08 10:00:10', $clock->now()->format('Y-m-d H:i:s'));
    }

    public function testAReviewStillRunningKeepsTheWaitGoing(): void
    {
        $controls = $this->createStub(OwnerControls::class);
        $controls->method('drain')->willReturn(true);
        $reviews = $this->createStub(ActiveReviews::class);
        $reviews->method('count')->willReturnOnConsecutiveCalls(2, 1, 0);
        $clock = new MockClock('2026-12-08 10:00:00 UTC');

        $tester = new CommandTester($this->command(new DrainCommand($controls, $this->createStub(ActiveBuilds::class), $reviews, $clock)));
        $tester->execute(['--wait' => true]);

        self::assertSame('2026-12-08 10:00:10', $clock->now()->format('Y-m-d H:i:s'));
    }

    public function testAFailingCommandReturnsItsStatusAfterTheDrainEnded(): void
    {
        $controls = $this->createMock(OwnerControls::class);
        $controls->method('drain')->willReturn(true);
        $controls->expects(self::once())->method('undrain');

        $tester = $this->tester($controls, 0, 0);

        self::assertSame(3, $tester->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'exit(3);']]));
    }

    public function testADrainTheOwnerPlacedEarlierIsLeftInPlace(): void
    {
        $controls = $this->createMock(OwnerControls::class);
        $controls->method('drain')->willReturn(false);
        $controls->expects(self::never())->method('undrain');

        $tester = $this->tester($controls, 0, 0);

        self::assertSame(Command::SUCCESS, $tester->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'exit(0);']]));
    }

    private function tester(OwnerControls $controls, int $builds, int $reviews): CommandTester
    {
        $active = $this->createStub(ActiveBuilds::class);
        $active->method('count')->willReturn($builds);
        $running = $this->createStub(ActiveReviews::class);
        $running->method('count')->willReturn($reviews);

        return new CommandTester($this->command(new DrainCommand($controls, $active, $running, new MockClock('2026-12-08 10:00:00 UTC'))));
    }

    private function idleReviews(): ActiveReviews
    {
        return $this->createStub(ActiveReviews::class);
    }

    private function command(DrainCommand $drain): Command
    {
        return new Command('intakt:drain')->setCode($drain);
    }
}
