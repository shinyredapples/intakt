<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

// The other holder is a second handle in this process, because flock() locks an open file, not a process; the clock moves only when the claim sleeps, so the boundary of the wait is exact.
#[CoversClass(DeployOwnership::class)]
#[CoversClass(DeployInProgress::class)]
final class DeployOwnershipTest extends TestCase
{
    private const int MICROSECONDS_OF_THE_WAIT = 2_000_000;

    private string $directory;

    /** @var resource|null */
    private mixed $holder = null;

    public function testADeployTakesALockGivenBackRightAtTheEndOfItsWait(): void
    {
        $clock = $this->clockThatGivesTheLockBackAfter(self::MICROSECONDS_OF_THE_WAIT);

        $claimed = new DeployOwnership($this->directory, $clock)->claim(static fn (): string => 'claimed');

        self::assertSame('claimed', $claimed);
        self::assertSame(self::MICROSECONDS_OF_THE_WAIT, $clock->sleptMicroseconds());
    }

    public function testADeployIsRefusedWhenTheLockIsGivenBackJustAfterItsWait(): void
    {
        $clock = $this->clockThatGivesTheLockBackAfter(self::MICROSECONDS_OF_THE_WAIT + 1);
        $worked = false;

        try {
            new DeployOwnership($this->directory, $clock)->claim(static function () use (&$worked): void {
                $worked = true;
            });
            self::fail('The deploy should have been refused.');
        } catch (DeployInProgress $refused) {
            self::assertStringContainsString('Another deploy is running', $refused->getMessage());
        }

        self::assertFalse($worked);
        self::assertSame(self::MICROSECONDS_OF_THE_WAIT, $clock->sleptMicroseconds());
    }

    public function testADeployTakesALockGivenBackWhileItsSleepOvershotTheEndOfItsWait(): void
    {
        $clock = $this->clockThatGivesTheLockBackAfter(1_970_000, self::MICROSECONDS_OF_THE_WAIT + 1_000);

        $claimed = new DeployOwnership($this->directory, $clock)->claim(static fn (): string => 'claimed');

        self::assertSame('claimed', $claimed);
    }

    public function testADeployNeverSleepsPastTheEndOfItsWaitAndTakesALockGivenBackBeforeIt(): void
    {
        $clock = $this->clockThatGivesTheLockBackAfter(1_990_000, 75_000);

        $claimed = new DeployOwnership($this->directory, $clock)->claim(static fn (): string => 'claimed');

        self::assertSame('claimed', $claimed);
        self::assertSame(self::MICROSECONDS_OF_THE_WAIT, $clock->sleptMicroseconds());
    }

    public function testUndrainIsRefusedAtOnceWithoutWaitingForTheLock(): void
    {
        $clock = $this->clockThatGivesTheLockBackAfter(1);

        try {
            new DeployOwnership($this->directory, $clock)->whileOwned(static fn (): bool => true);
            self::fail('The undrain should have been refused.');
        } catch (DeployInProgress $refused) {
            self::assertStringContainsString('The deploy lock is busy', $refused->getMessage());
        }

        self::assertSame(0, $clock->sleptMicroseconds());
    }

    public function testTheInstallCountsAsTakenWhileAnotherHandleOwnsTheLock(): void
    {
        self::assertTrue(new DeployOwnership($this->directory, $this->clockThatGivesTheLockBackAfter(1))->isTaken());
    }

    public function testTheInstallIsFreeOnceTheLockIsGivenBackAndTheProbeKeepsNoHoldOfIt(): void
    {
        $this->giveTheLockBack();
        $ownership = new DeployOwnership($this->directory, $this->clockThatGivesTheLockBackAfter(1));

        self::assertFalse($ownership->isTaken());

        $next = fopen($this->directory.'/intakt-deploy.lock', 'c');
        self::assertNotFalse($next);
        self::assertTrue(flock($next, LOCK_EX | LOCK_NB));
        fclose($next);
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-deploy-ownership-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
        $holder = fopen($this->directory.'/intakt-deploy.lock', 'c');
        self::assertNotFalse($holder);
        self::assertTrue(flock($holder, LOCK_EX | LOCK_NB));
        $this->holder = $holder;
    }

    protected function tearDown(): void
    {
        $this->giveTheLockBack();
        new Filesystem()->remove($this->directory);
    }

    private function clockThatGivesTheLockBackAfter(int $microseconds, ?int $firstSleepMicroseconds = null): SteppingClock
    {
        return new SteppingClock($microseconds, $this->giveTheLockBack(...), $firstSleepMicroseconds);
    }

    private function giveTheLockBack(): void
    {
        if (null !== $this->holder) {
            fclose($this->holder);
            $this->holder = null;
        }
    }
}
