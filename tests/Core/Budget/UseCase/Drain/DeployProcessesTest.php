<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Closure;
use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\DeployRun;
use Intakt\Core\Budget\UseCase\Drain\DeployStop;
use Intakt\Core\Budget\UseCase\Drain\MarkedProcesses;
use Intakt\Core\Budget\UseCase\Drain\ProcessesUnreadable;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\SteppingClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(DeployProcesses::class)]
#[CoversClass(MarkedProcesses::class)]
#[CoversClass(ProcessesUnreadable::class)]
#[CoversClass(DeployRun::class)]
#[CoversClass(DeployStop::class)]
final class DeployProcessesTest extends TestCase
{
    private const int SIGKILL = 9;

    private const int SIGTERM = 15;

    // A pid above every pid_max Linux allows, so the stand-in process it names can never be a real one this test would signal.
    private const int GHOST = 2147483646;

    private string $directory;

    private BufferedOutput $output;

    private string $seen = '';

    private DeployStop $stop;

    public function testACommandPastItsDeadlineIsEndedWithSigkillWhenItAndItsChildIgnoreSigterm(): void
    {
        $jumped = false;
        $processes = $this->processes(function (MockClock $time) use (&$jumped): void {
            if (!$jumped && null !== $this->pid('leader')) {
                $jumped = true;
                $time->modify('+3 hours');
            }
        });

        $run = $processes->run(['sh', '-c', 'trap "" TERM; sleep 600 & echo "child $!"; echo "leader $$"; wait'], new MockClock()->now()->modify('+1 hour'), $this->io());

        self::assertSame(DeployEnd::OutOfTime, $run->end);
        self::assertFalse($run->processesMayRemain());
        self::assertFalse($this->runs((int) $this->pid('leader')), 'The leader ignored SIGTERM, so only SIGKILL could end it.');
        self::assertFalse($this->runs((int) $this->pid('child')), 'The child ignored SIGTERM, so only SIGKILL could end it.');
    }

    // The stop is requested only once the command itself has ended, so it can only arrive while the cleanup waits for the child that ignores SIGTERM.
    public function testAStopRequestedWhileTheProcessesAreEndedWinsOverTheCommandsSuccess(): void
    {
        $processes = $this->processes(function (): void {
            $leader = $this->pid('leader');
            if (null !== $leader && !$this->runs($leader)) {
                $this->stop->request(self::SIGTERM);
            }
        });

        $run = $processes->run(['sh', '-c', '(trap "" TERM; exec sleep 600) & echo "child $!"; echo "leader $$"'], new MockClock()->now()->modify('+1 hour'), $this->io());

        self::assertSame(DeployEnd::Stopped, $run->end);
        self::assertSame(0, $run->exitCode);
        self::assertFalse($this->runs((int) $this->pid('child')));
    }

    public function testAProcessThatOutlivesSigkillIsNamedAsASurvivor(): void
    {
        $table = $this->directory.'/proc';
        new Filesystem()->mkdir($table);
        $processes = $this->processes(static function (): void {}, $table);

        $run = $processes->run(['sh', '-c', 'mkdir "$0/'.self::GHOST.'" && printf "'.self::GHOST.' (ghost) S 1 1 1\n" > "$0/'.self::GHOST.'/stat" && printf "%s=%s" '.MarkedProcesses::MARK.' "$'.MarkedProcesses::MARK.'" > "$0/'.self::GHOST.'/environ"', $table], new MockClock()->now()->modify('+1 hour'), $this->io());

        self::assertSame(DeployEnd::Ran, $run->end);
        self::assertSame([self::GHOST], $run->survivors);
        self::assertTrue($run->processesMayRemain());
    }

    public function testAProcessTableThatCannotBeReadStopsTheDeployBeforeItsCommandStarts(): void
    {
        $processes = $this->processes(static function (): void {}, $this->directory.'/no-proc');

        $run = $processes->run(['sh', '-c', 'echo "command ran"'], new MockClock()->now()->modify('+1 hour'), $this->io());

        self::assertSame(DeployEnd::NotStarted, $run->end);
        self::assertStringContainsString('could not read the running processes', $run->failure);
        self::assertStringNotContainsString('command ran', $this->output->fetch());
    }

    public function testAProcessTableThatBecomesUnreadableDuringTheCleanupLeavesItUnconfirmed(): void
    {
        $table = $this->directory.'/proc';
        new Filesystem()->mkdir($table);
        $processes = $this->processes(static function (): void {}, $table);

        $run = $processes->run(['sh', '-c', 'rmdir "$0"', $table], new MockClock()->now()->modify('+1 hour'), $this->io());

        self::assertSame(DeployEnd::Ran, $run->end);
        self::assertTrue($run->unconfirmed);
        self::assertTrue($run->processesMayRemain());
    }

    public function testADashLedProgramMissingFromThePathIsNotStarted(): void
    {
        $processes = $this->processes(static function (): void {});

        $run = $processes->run(['--no-such-program-'.bin2hex(random_bytes(4))], new MockClock()->now()->modify('+1 hour'), $this->io());

        self::assertSame(DeployEnd::NotStarted, $run->end);
        self::assertStringContainsString('was found on the PATH', $run->failure);
    }

    public function testADashLedPathIsRunAsAPath(): void
    {
        new Filesystem()->dumpFile($this->directory.'/-tools/deploy', "#!/bin/sh\necho \"dash-led path ran\"\n");
        new Filesystem()->chmod($this->directory.'/-tools/deploy', 0o755);
        $processes = $this->processes(static function (): void {});
        $here = getcwd();
        self::assertNotFalse($here);
        chdir($this->directory);

        try {
            $run = $processes->run(['-tools/deploy'], new MockClock()->now()->modify('+1 hour'), $this->io());
        } finally {
            chdir($here);
        }

        $output = $this->output->fetch();
        self::assertSame(0, $run->exitCode, $output);
        self::assertStringContainsString('dash-led path ran', $output);
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-deploy-processes-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
        $this->output = new BufferedOutput();
        $this->stop = new DeployStop();
    }

    protected function tearDown(): void
    {
        foreach (['leader', 'child'] as $role) {
            $pid = $this->pid($role);
            if (null !== $pid) {
                posix_kill($pid, self::SIGKILL);
            }
        }

        new Filesystem()->remove($this->directory);
    }

    /**
     * @param Closure(MockClock): void $afterSleep
     */
    private function processes(Closure $afterSleep, string $table = MarkedProcesses::TABLE): DeployProcesses
    {
        return new DeployProcesses(new SteppingClock($afterSleep), $this->stop, table: $table);
    }

    private function io(): SymfonyStyle
    {
        return new SymfonyStyle(new ArrayInput([]), $this->output);
    }

    private function pid(string $role): ?int
    {
        $this->seen .= $this->output->fetch();

        return 1 === preg_match('/^'.$role.' (\d+)$/m', $this->seen, $match) ? (int) $match[1] : null;
    }

    private function runs(int $pid): bool
    {
        $stat = @file_get_contents('/proc/'.$pid.'/stat');

        return false !== $stat && !in_array(explode(' ', substr($stat, (int) strrpos($stat, ')') + 2))[0], ['Z', 'X'], true);
    }
}
