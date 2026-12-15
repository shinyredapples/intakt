<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain {
    use Intakt\Tests\Core\Budget\UseCase\Drain\ScanRace;

    // Lets the leader fork a child and exit after the cleanup listed the processes and before it reads them, a moment no test can time otherwise; with nothing armed it passes through, so it is harmless to every later test in the process.
    function glob(string $pattern, int $flags = 0): array|false
    {
        // Called by its global name as a string, because the bare name resolves to this function.
        $glob = 'glob';
        $listing = $glob($pattern, $flags);

        if (ScanRace::$armed) {
            ScanRace::$armed = false;
            ScanRace::forkAfterTheListing();
        }

        return $listing;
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

    final class ScanRace
    {
        public static bool $armed = false;

        public static string $directory = '';

        public static function forkAfterTheListing(): void
        {
            touch(self::$directory.'/go');
            $deadline = microtime(true) + 5;

            do {
                $leader = (int) @file_get_contents(self::$directory.'/leader.pid');
                $stat = @file_get_contents(sprintf('/proc/%d/stat', $leader));
                $leaderGone = false === $stat || ' Z ' === substr($stat, (int) strrpos($stat, ')') + 1, 3);

                if ((int) @file_get_contents(self::$directory.'/child.pid') > 0 && $leaderGone) {
                    return;
                }

                usleep(1000);
            } while (microtime(true) < $deadline);

            throw new LogicException('The leader did not hand over to its child.');
        }
    }

    #[CoversClass(DeployProcesses::class)]
    #[CoversClass(LaunchedDeploy::class)]
    #[CoversClass(DeployEnd::class)]
    final class DeployProcessesScanRaceTest extends TestCase
    {
        public function testAChildForkedWhileTheCleanupScansIsStillStopped(): void
        {
            $directory = ScanRace::$directory;
            $script = 'echo $$ > "$1/leader.pid"; while [ ! -e "$1/go" ]; do sleep 0.01; done; sleep 60 & echo $! > "$1/child.pid"';
            $stop = static function () use ($directory): bool {
                if ((int) @file_get_contents($directory.'/leader.pid') < 1) {
                    return false;
                }

                ScanRace::$armed = true;

                return true;
            };

            try {
                $end = new DeployProcesses(new NativeClock())->run(['sh', '-c', $script, 'deploy', $directory], $stop);
            } finally {
                $child = (int) @file_get_contents($directory.'/child.pid');
            }

            self::assertSame(DeployEnd::Stopped, $end);
            self::assertGreaterThan(0, $child, 'the leader never forked its child');
            $stat = @file_get_contents(sprintf('/proc/%d/stat', $child));
            self::assertTrue(false === $stat || ' Z ' === substr($stat, (int) strrpos($stat, ')') + 1, 3), 'the child forked during the scan outlived the cleanup');
        }

        protected function setUp(): void
        {
            ScanRace::$directory = sys_get_temp_dir().'/deploy-scan-race-'.bin2hex(random_bytes(6));
            new Filesystem()->mkdir(ScanRace::$directory);
        }

        protected function tearDown(): void
        {
            ScanRace::$armed = false;
            $child = (int) @file_get_contents(ScanRace::$directory.'/child.pid');

            if ($child > 0) {
                posix_kill($child, SIGKILL);
            }

            new Filesystem()->remove(ScanRace::$directory);
        }
    }
}
