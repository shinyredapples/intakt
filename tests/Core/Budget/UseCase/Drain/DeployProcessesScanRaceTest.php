<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain {
    use Intakt\Tests\Core\Budget\UseCase\Drain\DeployProcessesScanRaceTest;

    // Lets the leader fork a child and exit after the cleanup listed the processes and before it reads them, a moment no test can time otherwise, or fails or lists nothing; without the test's marker files it passes through, so it is harmless to every later test in the process.
    /**
     * @return list<string>|false
     */
    function glob(string $pattern, int $flags = 0): array|false
    {
        if (is_file(DeployProcessesScanRaceTest::folder().'/'.DeployProcessesScanRaceTest::FAILED)) {
            return false;
        }

        if (is_file(DeployProcessesScanRaceTest::folder().'/'.DeployProcessesScanRaceTest::EMPTY)) {
            return [];
        }

        $noisy = DeployProcessesScanRaceTest::folder().'/'.DeployProcessesScanRaceTest::NOISY;

        if (is_file($noisy)) {
            unlink($noisy);

            return DeployProcessesScanRaceTest::listedWhileAnUnrelatedProcessComesAndGoes($pattern, $flags);
        }

        $listing = DeployProcessesScanRaceTest::listedForReal($pattern, $flags);
        $armed = DeployProcessesScanRaceTest::folder().'/'.DeployProcessesScanRaceTest::ARMED;

        // Armed before the launch, it waits for the leader's pid, so the listing made just before the launch passes through.
        if (is_file($armed) && (int) @file_get_contents(DeployProcessesScanRaceTest::folder().'/leader.pid') > 0) {
            unlink($armed);
            DeployProcessesScanRaceTest::forkAfterTheListing();
        }

        return $listing;
    }
}

namespace Intakt\Tests\Core\Budget\UseCase\Drain {
    use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
    use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
    use Intakt\Core\Budget\UseCase\Drain\LaunchedDeploy;
    use Intakt\Core\Budget\UseCase\Drain\ListedProcess;
    use Intakt\Core\Budget\UseCase\Drain\ProcessFinding;
    use Intakt\Tests\Support\ProcessStatusLine;
    use LogicException;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\Clock\ClockInterface;
    use Symfony\Component\Clock\DatePoint;
    use Symfony\Component\Clock\NativeClock;
    use Symfony\Component\Filesystem\Filesystem;

    #[CoversClass(DeployProcesses::class)]
    #[CoversClass(LaunchedDeploy::class)]
    #[CoversClass(ListedProcess::class)]
    #[CoversClass(DeployEnd::class)]
    #[CoversClass(ProcessFinding::class)]
    final class DeployProcessesScanRaceTest extends TestCase
    {
        public const string ARMED = 'armed';

        public const string NOISY = 'noisy';

        public const string FAILED = 'failed';

        public const string EMPTY = 'empty';

        // Nothing has reaped the leader when the scan reads it, so it is a zombie then, not a vanished process.
        public function testAChildForkedWhileTheCleanupScansIsStillStopped(): void
        {
            $folder = self::folder();
            $script = 'echo $$ > "$1/leader.pid"; while [ ! -e "$1/go" ]; do sleep 0.01; done; sleep 60 & echo $! > "$1/child.pid"';
            $stop = static function () use ($folder): bool {
                if ((int) @file_get_contents($folder.'/leader.pid') < 1) {
                    return false;
                }

                touch($folder.'/'.self::ARMED);

                return true;
            };

            $end = new DeployProcesses(new NativeClock())->run(['sh', '-c', $script, 'deploy', $folder], $stop);
            $child = (int) @file_get_contents($folder.'/child.pid');

            self::assertSame(DeployEnd::Stopped, $end);
            self::assertGreaterThan(0, $child, 'the leader never forked its child');
            self::assertFalse(ProcessStatusLine::isLive($child), 'the child forked during the scan outlived the cleanup');
        }

        public function testAChildOfAMarkedDetachedLeaderThatExitsWhileTheCleanupScansIsStillStopped(): void
        {
            $folder = self::folder();
            $detached = 'echo $$ > "$1/leader.pid"; while [ ! -e "$1/go" ]; do sleep 0.01; done; sleep 60 & echo $! > "$1/child.pid"';
            $launcher = 'setsid -- sh -c "$1" deploy "$2" & while [ ! -s "$2/leader.pid" ]; do sleep 0.01; done; exit 0';
            touch($folder.'/'.self::ARMED);

            $end = new DeployProcesses(new NativeClock())->run(['sh', '-c', $launcher, 'deploy', $detached, $folder], static fn (): bool => false);
            $child = (int) @file_get_contents($folder.'/child.pid');

            self::assertSame(DeployEnd::Succeeded, $end);
            self::assertGreaterThan(0, $child, 'the detached leader never forked its child');
            self::assertFalse(ProcessStatusLine::isLive($child), 'the child of the detached leader outlived the cleanup');
        }

        public function testACleanupWhoseProcessListingFailsEndsNotCleanedUp(): void
        {
            touch(self::folder().'/'.self::FAILED);

            $end = new DeployProcesses(self::clockPastEveryDeadline())->run(['true'], static fn (): bool => false);

            self::assertSame(DeployEnd::NotCleanedUp, $end);
        }

        public function testACleanupWhoseProcessListingIsEmptyEndsNotCleanedUp(): void
        {
            touch(self::folder().'/'.self::EMPTY);

            $end = new DeployProcesses(self::clockPastEveryDeadline())->run(['true'], static fn (): bool => false);

            self::assertSame(DeployEnd::NotCleanedUp, $end);
        }

        public function testACleanupWhoseProcessListingWorksEndsAsTheCommandDid(): void
        {
            $end = new DeployProcesses(self::clockPastEveryDeadline())->run(['true'], static fn (): bool => false);

            self::assertSame(DeployEnd::Succeeded, $end);
        }

        // The noise is armed at every clock sleep and reading; the command runs past the first poll, so the cleanup's first listing and later passes start as on a busy host, with a listed process gone before it is read.
        public function testUnrelatedProcessesThatComeAndGoDuringEachPassDoNotKeepTheCleanupFromEnding(): void
        {
            $folder = self::folder();
            $clock = self::createStub(ClockInterface::class);
            $clock->method('now')->willReturnCallback(static function () use ($folder): DatePoint {
                touch($folder.'/'.self::NOISY);

                return new DatePoint();
            });
            $clock->method('sleep')->willReturnCallback(static function (float|int $seconds) use ($folder): void {
                touch($folder.'/'.self::NOISY);
                usleep((int) ($seconds * 1_000_000));
            });

            $end = new DeployProcesses($clock)->run(['sleep', '0.2'], static fn (): bool => false);

            self::assertSame(DeployEnd::Succeeded, $end);
        }

        // One folder per PHPUnit process, because the override above knows no test instance.
        public static function folder(): string
        {
            return sys_get_temp_dir().'/intakt-scan-race-'.getmypid();
        }

        public static function forkAfterTheListing(): void
        {
            $folder = self::folder();
            touch($folder.'/go');

            for ($poll = 0; $poll < 5000; ++$poll) {
                $leader = (int) @file_get_contents($folder.'/leader.pid');

                if ((int) @file_get_contents($folder.'/child.pid') > 0 && !ProcessStatusLine::isLive($leader)) {
                    return;
                }

                usleep(1000);
            }

            throw new LogicException('The leader did not hand over to its child.');
        }

        // Called from the override, because only a call outside its namespace reaches the real function.
        /**
         * @return list<string>|false
         */
        public static function listedForReal(string $pattern, int $flags): array|false
        {
            return glob($pattern, $flags);
        }

        /**
         * @return list<string>|false
         */
        public static function listedWhileAnUnrelatedProcessComesAndGoes(string $pattern, int $flags): array|false
        {
            $nowhere = ['file', '/dev/null', 'r'];
            $discard = ['file', '/dev/null', 'w'];
            $unrelated = proc_open(['sleep', '60'], [$nowhere, $discard, $discard], $pipes);

            if (false === $unrelated) {
                throw new LogicException('The unrelated process did not start.');
            }

            try {
                return glob($pattern, $flags);
            } finally {
                proc_terminate($unrelated, SIGKILL);
                proc_close($unrelated);
            }
        }

        protected function setUp(): void
        {
            new Filesystem()->mkdir(self::folder());
        }

        protected function tearDown(): void
        {
            foreach (['child.pid', 'leader.pid'] as $name) {
                $pid = (int) @file_get_contents(self::folder().'/'.$name);

                if ($pid > 0 && ProcessStatusLine::isLive($pid)) {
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
    }
}
