<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain {
    use Intakt\Tests\Core\Budget\UseCase\Drain\EarlyLeader;

    // Holds the supervisor's first status read until the leader has exited, a moment no test can time otherwise; with nothing armed it passes through, so it is harmless to every later test in the process.
    function proc_get_status($process): array
    {
        if (null !== EarlyLeader::$pidFile) {
            EarlyLeader::waitUntilTheLeaderExited();
        }

        // Called by its global name as a string, because the bare name resolves to this function.
        $read = 'proc_get_status';
        $status = $read($process);

        if (EarlyLeader::$reportNoPid) {
            EarlyLeader::$reportNoPid = false;
            $status['pid'] = 0;
        }

        return $status;
    }

    function posix_kill(int $process_id, int $signal): bool
    {
        if (0 === $process_id) {
            EarlyLeader::$signaledOwnGroup = true;

            return false;
        }

        // Called by its global name as a string, because the bare name resolves to this function.
        $kill = 'posix_kill';

        return $kill($process_id, $signal);
    }
}

namespace Intakt\Tests\Core\Budget\UseCase\Drain {
    use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
    use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
    use Intakt\Core\Budget\UseCase\Drain\LaunchedDeploy;
    use LogicException;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\Clock\NativeClock;
    use Symfony\Component\Filesystem\Filesystem;
    use UnexpectedValueException;

    final class EarlyLeader
    {
        public static ?string $pidFile = null;

        public static bool $reportNoPid = false;

        public static bool $signaledOwnGroup = false;

        public static bool $leaderExited = false;

        public static function waitUntilTheLeaderExited(): void
        {
            $deadline = microtime(true) + 5;

            do {
                $leader = (int) @file_get_contents((string) self::$pidFile);
                $stat = $leader > 0 ? @file_get_contents(sprintf('/proc/%d/stat', $leader)) : '';

                if ($leader > 0 && (false === $stat || ' Z ' === substr($stat, (int) strrpos($stat, ')') + 1, 3))) {
                    self::$pidFile = null;
                    self::$leaderExited = true;

                    return;
                }

                usleep(1000);
            } while (microtime(true) < $deadline);

            throw new LogicException('The deploy leader did not exit.');
        }
    }

    #[CoversClass(DeployProcesses::class)]
    #[CoversClass(LaunchedDeploy::class)]
    #[CoversClass(DeployEnd::class)]
    final class DeployProcessesEarlyLeaderTest extends TestCase
    {
        private string $directory;

        public function testALeaderThatExitsBeforeItsPidIsReadStillLeavesItsChildTrackedAndStopped(): void
        {
            $leader = $this->directory.'/leader.pid';
            $child = $this->directory.'/child.pid';
            EarlyLeader::$pidFile = $leader;

            try {
                $end = new DeployProcesses(new NativeClock())->run(['sh', '-c', 'echo $$ > "$1"; sleep 60 & echo $! > "$2"; exit 0', 'deploy', $leader, $child], static fn (): bool => false);
            } finally {
                $pid = (int) @file_get_contents($child);
            }

            self::assertTrue(EarlyLeader::$leaderExited, 'the leader was still running when its pid was read');
            self::assertFalse(EarlyLeader::$signaledOwnGroup, 'cleanup signaled the supervisor\'s own process group');
            self::assertSame(DeployEnd::Succeeded, $end);
            self::assertGreaterThan(0, $pid);
            self::assertFalse(self::isLive($pid), 'the leader\'s child outlived the cleanup');
        }

        public function testALaunchWithoutAUsablePidIsRefusedBeforeAnySignal(): void
        {
            EarlyLeader::$reportNoPid = true;

            $this->expectException(UnexpectedValueException::class);

            try {
                $end = new DeployProcesses(new NativeClock())->run(['true'], static fn (): bool => false);
                self::fail(sprintf('The launch ended %s.', $end->value));
            } finally {
                self::assertFalse(EarlyLeader::$signaledOwnGroup, 'a signal went to the supervisor\'s own process group');
            }
        }

        protected function setUp(): void
        {
            $this->directory = sys_get_temp_dir().'/deploy-early-leader-'.bin2hex(random_bytes(6));
            new Filesystem()->mkdir($this->directory);
        }

        protected function tearDown(): void
        {
            EarlyLeader::$pidFile = null;
            EarlyLeader::$reportNoPid = false;
            EarlyLeader::$signaledOwnGroup = false;
            EarlyLeader::$leaderExited = false;
            new Filesystem()->remove($this->directory);
        }

        private static function isLive(int $pid): bool
        {
            $stat = @file_get_contents(sprintf('/proc/%d/stat', $pid));

            return false !== $stat && ' Z ' !== substr($stat, (int) strrpos($stat, ')') + 1, 3);
        }
    }
}
