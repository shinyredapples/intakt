<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain {
    use Intakt\Tests\Core\Budget\UseCase\Drain\DeployProcessesUnreadableEnvironmentTest;

    // Refuses the environment of the process the test names, as the kernel does for a process that is not dumpable, and can report that process under another user; without the test's marker file it passes through, so it is harmless to every later test in the process.
    function file_get_contents(string $filename): string|false
    {
        $hidden = DeployProcessesUnreadableEnvironmentTest::hiddenPid();

        if ($hidden > 0 && sprintf('/proc/%d/environ', $hidden) === $filename) {
            return false;
        }

        if ($hidden > 0 && sprintf('/proc/%d/status', $hidden) === $filename && DeployProcessesUnreadableEnvironmentTest::isForeign()) {
            return sprintf("Name:\tsleep\nUid:\t%1\$d\t%1\$d\t%1\$d\t%1\$d\n", posix_getuid() + 1);
        }

        return DeployProcessesUnreadableEnvironmentTest::readForReal($filename);
    }
}

namespace Intakt\Tests\Core\Budget\UseCase\Drain {
    use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
    use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
    use Intakt\Core\Budget\UseCase\Drain\LaunchedDeploy;
    use Intakt\Core\Budget\UseCase\Drain\ProcessFinding;
    use LogicException;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\Clock\ClockInterface;
    use Symfony\Component\Clock\DatePoint;
    use Symfony\Component\Clock\NativeClock;
    use Symfony\Component\Filesystem\Filesystem;

    #[CoversClass(DeployProcesses::class)]
    #[CoversClass(LaunchedDeploy::class)]
    #[CoversClass(DeployEnd::class)]
    #[CoversClass(ProcessFinding::class)]
    final class DeployProcessesUnreadableEnvironmentTest extends TestCase
    {
        private const string HIDDEN = 'hidden.pid';

        private const string FOREIGN = 'foreign';

        // The detached process leads a session of its own and its environment cannot be read, so nothing shows whether the deploy started it: it is neither signaled nor taken as gone.
        public function testADetachedProcessWhoseEnvironmentCannotBeReadLeavesTheCleanupNotCleanedUpAndIsNotSignaled(): void
        {
            $end = new DeployProcesses(self::clockPastEveryDeadline())->run(self::deployLeavingADetachedSleep(), static fn (): bool => false);

            self::assertSame(DeployEnd::NotCleanedUp, $end);
            self::assertTrue(self::isLive(self::hiddenPid()), 'the undetermined process was signaled');
        }

        public function testAProcessThatStartedBeforeTheLaunchIsLeftAloneWhenItsEnvironmentCannotBeRead(): void
        {
            $nowhere = ['file', '/dev/null', 'r'];
            $discard = ['file', '/dev/null', 'w'];
            $unrelated = proc_open(['sleep', '60'], [$nowhere, $discard, $discard], $pipes);

            if (false === $unrelated) {
                throw new LogicException('The unrelated process did not start.');
            }

            try {
                file_put_contents(self::folder().'/'.self::HIDDEN, (string) proc_get_status($unrelated)['pid']);
                usleep(50_000);

                $end = new DeployProcesses(new NativeClock())->run(['true'], static fn (): bool => false);

                self::assertSame(DeployEnd::Succeeded, $end);
                self::assertTrue(self::isLive(self::hiddenPid()), 'the unrelated process was signaled');
            } finally {
                proc_terminate($unrelated, SIGKILL);
                proc_close($unrelated);
            }
        }

        public function testAProcessThatHoldsNoneOfThisUsersIdsIsLeftAloneWhenItsEnvironmentCannotBeRead(): void
        {
            touch(self::folder().'/'.self::FOREIGN);

            $end = new DeployProcesses(self::clockPastEveryDeadline())->run(self::deployLeavingADetachedSleep(), static fn (): bool => false);

            self::assertSame(DeployEnd::Succeeded, $end);
            self::assertTrue(self::isLive(self::hiddenPid()), 'the process of another user was signaled');
        }

        // One folder per PHPUnit process, because the override above knows no test instance.
        public static function folder(): string
        {
            return sys_get_temp_dir().'/intakt-unreadable-environment-'.getmypid();
        }

        public static function hiddenPid(): int
        {
            return (int) self::readForReal(self::folder().'/'.self::HIDDEN);
        }

        public static function isForeign(): bool
        {
            return is_file(self::folder().'/'.self::FOREIGN);
        }

        // Called from the override, because only a call outside its namespace reaches the real function.
        public static function readForReal(string $filename): string|false
        {
            return @file_get_contents($filename);
        }

        protected function setUp(): void
        {
            new Filesystem()->mkdir(self::folder());
        }

        protected function tearDown(): void
        {
            $pid = self::hiddenPid();

            if ($pid > 0 && self::isLive($pid)) {
                posix_kill($pid, SIGKILL);
            }

            new Filesystem()->remove(self::folder());
        }

        /**
         * @return non-empty-list<string>
         */
        private static function deployLeavingADetachedSleep(): array
        {
            $detached = 'echo $$ > "$1/next.pid"; mv "$1/next.pid" "$1/'.self::HIDDEN.'"; exec sleep 60';
            $launcher = 'setsid -- sh -c "$1" deploy "$2" & while [ ! -s "$2/'.self::HIDDEN.'" ]; do sleep 0.01; done; exit 0';

            return ['sh', '-c', $launcher, 'deploy', $detached, self::folder()];
        }

        // Every reading is an hour after the last, so every deadline has passed by its next look; the sleeps are real, so the command gets to end.
        private static function clockPastEveryDeadline(): ClockInterface
        {
            $now = new DatePoint();
            $clock = self::createStub(ClockInterface::class);
            $clock->method('now')->willReturnCallback(static function () use (&$now): DatePoint {
                return $now = $now->modify('+1 hour');
            });
            $clock->method('sleep')->willReturnCallback(static function (float|int $seconds): void {
                usleep((int) ($seconds * 1_000_000));
            });

            return $clock;
        }

        private static function isLive(int $pid): bool
        {
            $stat = $pid > 0 ? self::readForReal(sprintf('/proc/%d/stat', $pid)) : false;

            return false !== $stat && ' Z ' !== substr($stat, (int) strrpos($stat, ')') + 1, 3);
        }
    }
}
