<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain {
    use Intakt\Tests\Core\Budget\UseCase\Drain\DeployProcessesScanRaceTest;

    // Lets the leader fork a child and exit after the cleanup listed the processes and before it reads them, a moment no test can time otherwise; without the test's marker file it passes through, so it is harmless to every later test in the process.
    /**
     * @return list<string>|false
     */
    function glob(string $pattern, int $flags = 0): array|false
    {
        $listing = DeployProcessesScanRaceTest::listedForReal($pattern, $flags);
        $armed = DeployProcessesScanRaceTest::folder().'/'.DeployProcessesScanRaceTest::ARMED;

        if (is_file($armed)) {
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
    use Intakt\Core\Budget\UseCase\Drain\ProcessFinding;
    use LogicException;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\Clock\NativeClock;
    use Symfony\Component\Filesystem\Filesystem;

    #[CoversClass(DeployProcesses::class)]
    #[CoversClass(LaunchedDeploy::class)]
    #[CoversClass(DeployEnd::class)]
    #[CoversClass(ProcessFinding::class)]
    final class DeployProcessesScanRaceTest extends TestCase
    {
        public const string ARMED = 'armed';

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
            self::assertFalse(self::isLive($child), 'the child forked during the scan outlived the cleanup');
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
            self::assertFalse(self::isLive($child), 'the child of the detached leader outlived the cleanup');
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

                if ((int) @file_get_contents($folder.'/child.pid') > 0 && !self::isLive($leader)) {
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

        protected function setUp(): void
        {
            new Filesystem()->mkdir(self::folder());
        }

        protected function tearDown(): void
        {
            foreach (['child.pid', 'leader.pid'] as $name) {
                $pid = (int) @file_get_contents(self::folder().'/'.$name);

                if ($pid > 0 && self::isLive($pid)) {
                    posix_kill($pid, SIGKILL);
                }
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
