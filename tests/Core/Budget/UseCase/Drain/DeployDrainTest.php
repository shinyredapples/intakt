<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Budget\UseCase\Drain\DrainCommand;
use Intakt\Core\Lanes\Contract\ActiveBuilds;
use Intakt\Core\Review\Contract\ActiveReviews;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

// Through the install's own controls and guard, because the deploy's promise is what the workers see while it waits.
#[Group('persistence')]
#[CoversClass(DrainCommand::class)]
final class DeployDrainTest extends KernelTestCase
{
    public function testTheDeployClosesReviewAdmissionBeforeItLooksForIdle(): void
    {
        $guard = self::getContainer()->get(StartGuard::class);
        self::assertInstanceOf(StartGuard::class, $guard);
        $admittedWhileLooking = [];
        $reviews = self::createStub(ActiveReviews::class);
        $reviews->method('count')->willReturnCallback(static function () use ($guard, &$admittedWhileLooking): int {
            $admittedWhileLooking[] = $guard->decideRound()->admits();

            return 0;
        });

        $status = $this->deploy(self::createStub(ActiveBuilds::class), $reviews);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame([false], $admittedWhileLooking);
        self::assertTrue($guard->decideRound()->admits());
    }

    public function testTheDeploysCleanupKeepsADrainTheOwnerPlacedWhileItWaited(): void
    {
        $controls = $this->controls();
        $builds = self::createStub(ActiveBuilds::class);
        $builds->method('count')->willReturnCallback(static function () use ($controls): int {
            self::assertTrue($controls->undrain());
            self::assertTrue($controls->drain());

            return 0;
        });

        $status = $this->deploy($builds, self::createStub(ActiveReviews::class));

        self::assertSame(Command::SUCCESS, $status);
        self::assertNotNull($controls->drainedSince());
    }

    public function testAnUndrainWhileTheDeployRunsKeepsItsDrainSoASecondDeployRunsNothing(): void
    {
        $guard = self::getContainer()->get(StartGuard::class);
        self::assertInstanceOf(StartGuard::class, $guard);
        $second = null;
        $kept = null;
        $roundsAfterUndrain = null;
        $builds = self::createStub(ActiveBuilds::class);
        $builds->method('count')->willReturnCallback(function () use ($guard, &$second, &$kept, &$roundsAfterUndrain): int {
            if (null === $second) {
                $kept = $this->controls()->undrain();
                $roundsAfterUndrain = $guard->decideRound()->admits();
                $second = $this->deploy(self::createStub(ActiveBuilds::class), self::createStub(ActiveReviews::class));
            }

            return 0;
        });

        $status = $this->deploy($builds, self::createStub(ActiveReviews::class));

        self::assertSame(Command::SUCCESS, $status);
        self::assertTrue($kept);
        self::assertFalse($roundsAfterUndrain);
        self::assertSame(Command::FAILURE, $second);
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
    }

    private function deploy(ActiveBuilds $builds, ActiveReviews $reviews): int
    {
        $deploy = new DrainCommand($this->controls(), $builds, $reviews, new MockClock());

        return new CommandTester(new Command('intakt:drain')->setCode($deploy))->execute(['--wait' => true, 'program' => [PHP_BINARY, '-r', 'exit(0);']]);
    }

    private function controls(): OwnerControls
    {
        $controls = self::getContainer()->get(OwnerControls::class);
        self::assertInstanceOf(OwnerControls::class, $controls);

        return $controls;
    }
}
