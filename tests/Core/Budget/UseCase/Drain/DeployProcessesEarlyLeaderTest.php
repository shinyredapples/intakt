<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain {
    use Intakt\Tests\Core\Budget\UseCase\Drain\DeployProcessesEarlyLeaderTest;

    // Holds the supervisor's first status read until the leader has exited, a moment no test can time otherwise, or reports no pid; without the test's marker files it passes through, so it is harmless to every later test in the process.
    /**
     * @param resource $process
     *
     * @return array{command: string, pid: int, running: bool, signaled: bool, stopped: bool, exitcode: int, termsig: int, stopsig: int}
     */
    function proc_get_status($process): array
    {
        $folder = DeployProcessesEarlyLeaderTest::folder();

        if (is_file($folder.'/'.DeployProcessesEarlyLeaderTest::HOLD)) {
            DeployProcessesEarlyLeaderTest::waitUntilTheLeaderExited();
        }

        $status = DeployProcessesEarlyLeaderTest::statusForReal($process);

        if (is_file($folder.'/'.DeployProcessesEarlyLeaderTest::NO_PID)) {
            unlink($folder.'/'.DeployProcessesEarlyLeaderTest::NO_PID);
            $status['pid'] = 0;
        }

        return $status;
    }

    // Swallows and records a signal to process group 0, because that group is the supervisor's own and a lost leader pid once sent it there; every other signal passes through.
    function posix_kill(int $process_id, int $signal): bool
    {
        if (0 === $process_id) {
            touch(DeployProcessesEarlyLeaderTest::folder().'/'.DeployProcessesEarlyLeaderTest::OWN_GROUP);

            return false;
        }

        return DeployProcessesEarlyLeaderTest::killedForReal($process_id, $signal);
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

    #[CoversClass(DeployProcesses::class)]
    #[CoversClass(LaunchedDeploy::class)]
    #[CoversClass(DeployEnd::class)]
    final class DeployProcessesEarlyLeaderTest extends TestCase
    {
        public const string HOLD = 'hold';

        public const string NO_PID = 'no-pid';

        public const string OWN_GROUP = 'own-group';

        private const string HELD = 'held';

        public function testALeaderThatExitsBeforeItsPidIsReadStillLeavesItsChildTrackedAndStopped(): void
        {
            $folder = self::folder();
            touch($folder.'/'.self::HOLD);

            $end = new DeployProcesses(new NativeClock())->run(['sh', '-c', 'echo $$ > "$1/leader.pid"; sleep 60 & echo $! > "$1/child.pid"; exit 0', 'deploy', $folder], static fn (): bool => false);
            $child = (int) @file_get_contents($folder.'/child.pid');

            self::assertFileExists($folder.'/'.self::HELD, 'the leader was still running when its pid was read');
            self::assertFileDoesNotExist($folder.'/'.self::OWN_GROUP, 'cleanup signaled the supervisor\'s own process group');
            self::assertSame(DeployEnd::Succeeded, $end);
            self::assertGreaterThan(0, $child);
            self::assertFalse(self::isLive($child), 'the leader\'s child outlived the cleanup');
        }

        public function testALaunchWithoutAUsablePidIsRefusedBeforeAnySignal(): void
        {
            touch(self::folder().'/'.self::NO_PID);

            try {
                $end = new DeployProcesses(new NativeClock())->run(['true'], static fn (): bool => false);
                self::fail(sprintf('The launch ended %s.', $end->value));
            } catch (UnexpectedValueException $refusal) {
                self::assertStringContainsString('without a usable process id', $refusal->getMessage());
            }

            self::assertFileDoesNotExist(self::folder().'/'.self::OWN_GROUP, 'a signal went to the supervisor\'s own process group');
        }

        // One folder per PHPUnit process, because the overrides above know no test instance.
        public static function folder(): string
        {
            return sys_get_temp_dir().'/intakt-early-leader-'.getmypid();
        }

        public static function waitUntilTheLeaderExited(): void
        {
            $folder = self::folder();

            for ($poll = 0; $poll < 5000; ++$poll) {
                $leader = (int) @file_get_contents($folder.'/leader.pid');

                if ($leader > 0 && !self::isLive($leader)) {
                    rename($folder.'/'.self::HOLD, $folder.'/'.self::HELD);

                    return;
                }

                usleep(1000);
            }

            throw new LogicException('The deploy leader did not exit.');
        }

        // Called from the overrides, because only a call outside their namespace reaches the real function.
        /**
         * @param resource $process
         *
         * @return array{command: string, pid: int, running: bool, signaled: bool, stopped: bool, exitcode: int, termsig: int, stopsig: int}
         */
        public static function statusForReal($process): array
        {
            return proc_get_status($process);
        }

        public static function killedForReal(int $process, int $signal): bool
        {
            return posix_kill($process, $signal);
        }

        protected function setUp(): void
        {
            new Filesystem()->mkdir(self::folder());
        }

        protected function tearDown(): void
        {
            $child = (int) @file_get_contents(self::folder().'/child.pid');

            if ($child > 0 && self::isLive($child)) {
                posix_kill($child, SIGKILL);
            }

            new Filesystem()->remove(self::folder());
        }

        private static function isLive(int $pid): bool
        {
            $stat = @file_get_contents(sprintf('/proc/%d/stat', $pid));

            return false !== $stat && ' Z ' !== substr($stat, (int) strrpos($stat, ')') + 1, 3);
        }
    }
}
