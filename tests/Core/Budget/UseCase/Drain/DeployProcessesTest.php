<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Closure;
use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\LaunchedDeploy;
use Intakt\Core\Budget\UseCase\Drain\ProcessFinding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(DeployProcesses::class)]
#[CoversClass(DeployEnd::class)]
#[CoversClass(LaunchedDeploy::class)]
#[CoversClass(ProcessFinding::class)]
final class DeployProcessesTest extends TestCase
{
    private string $directory;

    public function testACommandThatExitsCleanlyEndsSucceeded(): void
    {
        $end = $this->processes()->run(['sh', '-c', 'exit 0'], static fn (): bool => false);

        self::assertSame(DeployEnd::Succeeded, $end);
    }

    public function testAMissingProgramEndsInALaunchFailure(): void
    {
        $end = $this->processes()->run(['intakt-no-such-program'], static fn (): bool => false);

        self::assertSame(DeployEnd::LaunchFailed, $end);
    }

    public function testACommandThatExitsNonzeroEndsFailedAndItsLeftoverChildIsStopped(): void
    {
        $pid = $this->path('child.pid');
        $end = $this->processes()->run(['sh', '-c', sprintf('sleep 60 & echo $! > %s; exit 3', $pid)], static fn (): bool => false);

        self::assertSame(DeployEnd::Failed, $end);
        self::assertFalse($this->isLive((int) file_get_contents($pid)));
    }

    public function testAStopCheckThatThrowsStillCleansUpTheDeploysProcesses(): void
    {
        $pid = $this->path('child.pid');
        $script = 'sleep 60 & echo $! > "$1"; wait';
        $child = 0;
        $stop = static function () use ($pid, &$child): bool {
            $child = (int) @file_get_contents($pid);

            if ($child > 0) {
                throw new RuntimeException('stop check failed');
            }

            return false;
        };

        try {
            (void) $this->processes()->run(['sh', '-c', $script, 'deploy', $pid], $stop);
            self::fail('The stop check did not throw.');
        } catch (RuntimeException $failure) {
            self::assertSame('stop check failed', $failure->getMessage());
        }

        self::assertGreaterThan(0, $child);
        self::assertFalse($this->isLive($child), 'the descendant outlived the failed stop check');
    }

    public function testADescendantStillPresentAtTheDeadlineEndsNotCleanedUp(): void
    {
        $pid = $this->path('child.pid');
        $child = 0;

        try {
            $end = $this->processes($this->clockPastEveryDeadline())->run(['sh', '-c', 'trap "" TERM; sleep 60 & echo $! > "$1"; exit 0', 'deploy', $pid], static fn (): bool => false);
            $child = (int) file_get_contents($pid);

            self::assertSame(DeployEnd::NotCleanedUp, $end);
            self::assertTrue($this->isLive($child), 'the descendant the result reports as left is gone');
        } finally {
            if ($child > 0) {
                posix_kill($child, SIGKILL);
            }
        }
    }

    public function testAStopRequestCleansUpADescendantThatLeftTheGroupAndKeptTheMarker(): void
    {
        $pid = $this->path('child.pid');
        $script = sprintf('setsid sh -c \'echo $$ > %s; exec sleep 60\' & sleep 60', $pid);
        $stop = function () use ($pid): bool {
            return is_file($pid) && '' !== trim((string) file_get_contents($pid));
        };

        $end = $this->processes()->run(['sh', '-c', $script], $stop);

        self::assertSame(DeployEnd::Stopped, $end);
        self::assertFalse($this->isLive((int) file_get_contents($pid)));
    }

    public function testAGroupWhoseOnlyMemberLeftIsAZombieCountsAsCleanedUp(): void
    {
        $inner = 'sleep 0.2 & echo $! > "$1/zombie.pid"; echo $$ > "$1/parent.pid"; exec env -i setsid -- sleep 60';
        $outer = 'sh -c "$1" deploy "$2" & while [ ! -e "$2/go" ]; do sleep 0.01; done; exit 0';
        $stop = function (): bool {
            if ($this->isZombie((int) @file_get_contents($this->path('zombie.pid'))) && $this->leadsItsOwnGroup((int) @file_get_contents($this->path('parent.pid')))) {
                touch($this->path('go'));
            }

            return false;
        };

        try {
            $end = $this->processes()->run(['sh', '-c', $outer, 'deploy', $inner, $this->directory], $stop);

            self::assertTrue($this->isZombie((int) file_get_contents($this->path('zombie.pid'))), 'the group did not end with only a zombie in it');
            self::assertSame(DeployEnd::Succeeded, $end);
        } finally {
            posix_kill((int) @file_get_contents($this->path('parent.pid')), SIGKILL);
        }
    }

    public function testAProgramNamedLikeAnOptionRunsAsACommand(): void
    {
        $bin = $this->path('bin');
        mkdir($bin);
        $program = $bin.'/--version';
        file_put_contents($program, sprintf("#!/bin/sh\necho ran \"\$@\" > %s\n", $this->path('out')));
        chmod($program, 0o755);
        $found = $this->withPath($bin, fn (): DeployEnd => $this->processes()->run(['--version', 'x'], static fn (): bool => false));

        self::assertSame(DeployEnd::Succeeded, $found);
        self::assertSame("ran x\n", file_get_contents($this->path('out')));
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/deploy-processes-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    private function processes(?ClockInterface $clock = null): DeployProcesses
    {
        return new DeployProcesses($clock ?? new NativeClock());
    }

    // Each reading is an hour after the last, so every deadline the cleanup sets has passed by its next look.
    private function clockPastEveryDeadline(): ClockInterface
    {
        $now = new DatePoint();
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturnCallback(static function () use (&$now): DatePoint {
            return $now = $now->modify('+1 hour');
        });

        return $clock;
    }

    private function path(string $name): string
    {
        return $this->directory.'/'.$name;
    }

    private function isLive(int $pid): bool
    {
        $stat = @file_get_contents(sprintf('/proc/%d/stat', $pid));

        return false !== $stat && !str_contains(substr($stat, (int) strrpos($stat, ')')), ' Z ');
    }

    private function isZombie(int $pid): bool
    {
        $stat = $pid > 0 ? @file_get_contents(sprintf('/proc/%d/stat', $pid)) : false;

        return false !== $stat && str_starts_with(substr($stat, (int) strrpos($stat, ')')), ') Z ');
    }

    // The test lets the deploy end only after the parent's setsid, because until then the parent is still a live member of the launch's group.
    private function leadsItsOwnGroup(int $pid): bool
    {
        $stat = $pid > 0 ? @file_get_contents(sprintf('/proc/%d/stat', $pid)) : false;

        if (false === $stat) {
            return false;
        }

        $fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));

        return (int) $fields[2] === $pid;
    }

    private function withPath(string $folder, Closure $work): mixed
    {
        $before = getenv('PATH');
        putenv('PATH='.$folder.':'.$before);

        try {
            return $work();
        } finally {
            putenv('PATH='.$before);
        }
    }
}
