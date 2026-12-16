<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain {
    use Intakt\Tests\Core\Budget\UseCase\Drain\DeployProcessesUnreadableEnvironmentTest;

    // Refuses the environment of the process the test names, as the kernel does for a process that is not dumpable, and can report that process under another user; it can also let a named process fork and exit at the one read a test picks, a moment no test can time otherwise. Without the test's marker files it passes through, so it is harmless to every later test in the process.
    function file_get_contents(string $filename): string|false
    {
        $hidden = DeployProcessesUnreadableEnvironmentTest::hiddenPid();
        $racer = DeployProcessesUnreadableEnvironmentTest::racerPid();

        if ($racer > 0 && sprintf('/proc/%d/environ', $racer) === $filename && DeployProcessesUnreadableEnvironmentTest::disarm(DeployProcessesUnreadableEnvironmentTest::ARMED)) {
            DeployProcessesUnreadableEnvironmentTest::handOverToTheChildOf($racer);

            // Some kernels refuse a zombie's environment and others show it empty; the empty one is the case that reads as an unmarked process.
            return DeployProcessesUnreadableEnvironmentTest::readForReal($filename) ?: '';
        }

        if ($hidden > 0 && sprintf('/proc/%d/environ', $hidden) === $filename) {
            touch(DeployProcessesUnreadableEnvironmentTest::folder().'/'.DeployProcessesUnreadableEnvironmentTest::SCANNED);

            return false;
        }

        if ($hidden > 0 && sprintf('/proc/%d/stat', $hidden) === $filename && DeployProcessesUnreadableEnvironmentTest::disarm(DeployProcessesUnreadableEnvironmentTest::NEXT_PASS)) {
            DeployProcessesUnreadableEnvironmentTest::handOverToTheChildOf($hidden);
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
        public const string ARMED = 'armed';

        public const string SCANNED = 'scanned';

        public const string NEXT_PASS = 'next-pass';

        private const string HIDDEN = 'hidden.pid';

        private const string RACER = 'racer.pid';

        private const string FOREIGN = 'foreign';

        // The marked leader runs in a session whose leader carries no mark and reaps nothing, so it stays a zombie once it exits; it forks and exits after the cleanup read its status line and before it reads its environment.
        public function testAChildOfAMarkedLeaderThatExitsBetweenTheReadsOfItsStatusAndItsEnvironmentIsStillStopped(): void
        {
            $folder = self::folder();
            $racer = 'echo $$ > "$1/'.self::RACER.'"; read go < "$1/go"; sleep 60 & echo $! > "$1/child.pid"';
            $session = 'INTAKT_DEPLOY_MARK=$1 sh -c "$2" racer "$3" & echo $$ > "$3/session.pid"; exec sleep 60';
            $launcher = 'mark=$INTAKT_DEPLOY_MARK; (unset INTAKT_DEPLOY_MARK; exec setsid -- sh -c "$1" session "$mark" "$2" "$3") & while [ ! -s "$3/'.self::RACER.'" ]; do sleep 0.01; done; exit 0';
            touch($folder.'/'.self::ARMED);

            $end = new DeployProcesses(new NativeClock())->run(['sh', '-c', $launcher, 'deploy', $session, $racer, $folder], static fn (): bool => false);
            $child = (int) self::readForReal($folder.'/child.pid');

            self::assertSame(DeployEnd::Succeeded, $end);
            self::assertGreaterThan(0, $child, 'the marked leader never forked its child');
            self::assertFalse(self::isLive($child), 'the child of the marked leader outlived the cleanup');
        }

        // The first pass finds the process undetermined; in the next one it forks and exits after the listing and before it is read, so only a fresh listing shows its child.
        public function testAChildOfAnUndeterminedProcessThatExitsDuringTheNextPassIsStillStopped(): void
        {
            $folder = self::folder();
            $clock = self::createStub(ClockInterface::class);
            $clock->method('now')->willReturnCallback(static fn (): DatePoint => new DatePoint());
            $clock->method('sleep')->willReturnCallback(static function (float|int $seconds) use ($folder): void {
                if (self::disarm(self::SCANNED)) {
                    touch($folder.'/'.self::NEXT_PASS);
                }

                usleep((int) ($seconds * 1_000_000));
            });
            $detached = 'echo $$ > "$1/'.self::HIDDEN.'"; read go < "$1/go"; sleep 60 & echo $! > "$1/child.pid"';
            $launcher = 'setsid -- sh -c "$1" deploy "$2" & while [ ! -s "$2/'.self::HIDDEN.'" ]; do sleep 0.01; done; exit 0';

            $end = new DeployProcesses($clock)->run(['sh', '-c', $launcher, 'deploy', $detached, $folder], static fn (): bool => false);
            $child = (int) self::readForReal($folder.'/child.pid');

            self::assertSame(DeployEnd::Succeeded, $end);
            self::assertGreaterThan(0, $child, 'the undetermined process never forked its child');
            self::assertFalse(self::isLive($child), 'the child of the undetermined process outlived the cleanup');
        }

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

        public static function racerPid(): int
        {
            return (int) self::readForReal(self::folder().'/'.self::RACER);
        }

        public static function isForeign(): bool
        {
            return is_file(self::folder().'/'.self::FOREIGN);
        }

        public static function disarm(string $marker): bool
        {
            return is_file(self::folder().'/'.$marker) && unlink(self::folder().'/'.$marker);
        }

        public static function handOverToTheChildOf(int $parent): void
        {
            file_put_contents(self::folder().'/go', "go\n");

            for ($poll = 0; $poll < 5000; ++$poll) {
                if ((int) self::readForReal(self::folder().'/child.pid') > 0 && !self::isLive($parent)) {
                    return;
                }

                usleep(1000);
            }

            throw new LogicException('The process did not hand over to its child.');
        }

        // Called from the override, because only a call outside its namespace reaches the real function.
        public static function readForReal(string $filename): string|false
        {
            return @file_get_contents($filename);
        }

        protected function setUp(): void
        {
            new Filesystem()->mkdir(self::folder());
            posix_mkfifo(self::folder().'/go', 0o600);
        }

        protected function tearDown(): void
        {
            foreach ([self::HIDDEN, self::RACER, 'child.pid', 'session.pid'] as $name) {
                $pid = (int) self::readForReal(self::folder().'/'.$name);

                if ($pid > 0 && self::isLive($pid)) {
                    posix_kill($pid, SIGKILL);
                }
            }

            new Filesystem()->remove(self::folder());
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

        /**
         * @return non-empty-list<string>
         */
        private static function deployLeavingADetachedSleep(): array
        {
            $detached = 'echo $$ > "$1/next.pid"; mv "$1/next.pid" "$1/'.self::HIDDEN.'"; exec sleep 60';
            $launcher = 'setsid -- sh -c "$1" deploy "$2" & while [ ! -s "$2/'.self::HIDDEN.'" ]; do sleep 0.01; done; exit 0';

            return ['sh', '-c', $launcher, 'deploy', $detached, self::folder()];
        }

        private static function isLive(int $pid): bool
        {
            $stat = $pid > 0 ? self::readForReal(sprintf('/proc/%d/stat', $pid)) : false;

            return false !== $stat && ' Z ' !== substr($stat, (int) strrpos($stat, ')') + 1, 3);
        }
    }
}
