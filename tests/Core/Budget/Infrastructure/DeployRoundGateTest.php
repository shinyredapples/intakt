<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartRefused;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployRoundGate;
use Intakt\Core\Budget\Infrastructure\RoundOpening;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

// Each gate opens the lock file on its own, and an operating-system file lock taken through one opening conflicts with one taken through another also within one process, so the nesting below stands for two processes in a forced order.
#[CoversClass(DeployRoundGate::class)]
#[CoversClass(RoundOpening::class)]
#[UsesClass(DeployLockUnreadable::class)]
#[UsesClass(StartRefused::class)]
#[UsesClass(StartDecision::class)]
final class DeployRoundGateTest extends TestCase
{
    private string $directory;

    public function testARoundIsAdmittedWhileNoDeployRunsItsCommand(): void
    {
        self::assertSame('opened', $this->gate()->whileAdmitted(static fn (): string => 'opened'));
    }

    public function testTwoRoundsAreAdmittedAtOnce(): void
    {
        $second = $this->gate();

        self::assertSame('both opened', $this->gate()->whileAdmitted(static fn (): string => $second->whileAdmitted(static fn (): string => 'both opened')));
    }

    public function testARoundIsRefusedAsDrainingWhileADeployRunsItsCommand(): void
    {
        $round = $this->gate();

        try {
            $this->gate()->whileClosed(static fn (): string => $round->whileAdmitted(static fn (): string => 'opened'));
            self::fail('The round was admitted while the gate was closed.');
        } catch (StartRefused $refused) {
            self::assertSame(StartDecision::Draining, $refused->decision);
        }
    }

    public function testADeployCannotCloseTheGateWhileARoundIsBeingRecorded(): void
    {
        $deploy = $this->gate();

        $this->expectException(RoundOpening::class);

        $this->gate()->whileAdmitted(static fn (): string => $deploy->whileClosed(static fn (): string => 'deploy ran'));
    }

    public function testARoundIsAdmittedAgainOnceTheDeployCommandHasEnded(): void
    {
        $this->gate()->whileClosed(static fn (): string => 'deploy ran');

        self::assertSame('opened', $this->gate()->whileAdmitted(static fn (): string => 'opened'));
    }

    public function testTheGateIsOpenAgainAfterTheDeployCommandThrew(): void
    {
        try {
            $this->gate()->whileClosed(static fn (): never => throw new RuntimeException('the command failed'));
        } catch (RuntimeException) {
        }

        self::assertSame('opened', $this->gate()->whileAdmitted(static fn (): string => 'opened'));
    }

    public function testAGatePathThatIsNotARegularFileCannotBeChecked(): void
    {
        new Filesystem()->mkdir($this->directory);
        self::assertTrue(posix_mkfifo($this->directory.'/intakt-deploy-rounds.lock', 0600));

        $this->expectException(DeployLockUnreadable::class);

        $this->gate()->whileAdmitted(static fn (): string => 'opened');
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-round-gate-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    private function gate(): DeployRoundGate
    {
        return new DeployRoundGate($this->directory);
    }
}
