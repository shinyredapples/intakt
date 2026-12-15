<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Closure;
use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(DeployProcesses::class)]
#[CoversClass(DeployEnd::class)]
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

    public function testALeaderThatExitsAtOnceStillLeavesItsGroupTrackedUntilCleanupEnds(): void
    {
        $go = $this->path('go');
        $pid = $this->path('child.pid');
        $observed = $this->path('observed');
        // The leader exits only after the stop callback saw the child live and said go, so the order is forced: child live, leader gone, then cleanup.
        $script = sprintf('(trap "" TERM; echo $$ > %s; sleep 60) & while [ ! -e %s ]; do sleep 0.01; done; exit 0', $pid, $go);

        $end = $this->processes()->run(['sh', '-c', $script], function () use ($pid, $go, $observed): bool {
            if (is_file($pid) && $this->isLive((int) file_get_contents($pid))) {
                file_put_contents($observed, 'live');
                touch($go);
            }

            return false;
        });

        self::assertSame(DeployEnd::Succeeded, $end);
        self::assertFileExists($observed);
        self::assertFalse($this->isLive((int) file_get_contents($pid)), 'cleanup ended with the descendant still present');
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

    private function processes(): DeployProcesses
    {
        return new DeployProcesses(new NativeClock());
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
