<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Closure;
use Intakt\Core\Budget\UseCase\Drain\DeployLaunch;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessFinding;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessScan;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessStatus;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessTable;
use Intakt\Core\Budget\UseCase\Drain\DeployScan;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\ScriptedProcessTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(DeployProcessScan::class)]
#[CoversClass(DeployScan::class)]
#[CoversClass(DeployProcessTable::class)]
#[CoversClass(DeployProcessStatus::class)]
#[CoversClass(DeployProcessFinding::class)]
#[CoversClass(DeployLaunch::class)]
final class DeployProcessScanTest extends TestCase
{
    private const int GROUP = 4000;

    private string $directory;

    private int $listings = 0;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/deploy-process-scan-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        stream_wrapper_register(ScriptedProcessTable::SCHEME, ScriptedProcessTable::class);
    }

    protected function tearDown(): void
    {
        ScriptedProcessTable::$before = null;
        stream_wrapper_unregister(ScriptedProcessTable::SCHEME);
        new Filesystem()->remove($this->directory);
    }

    // The parent is a zombie by its read, as one that forked and exited after the listing; its child is in the next listing only, so a scan that trusts one listing misses it.
    public function testAChildOfAProcessThatEndedAfterTheListingIsFoundByTheSameScan(): void
    {
        $this->process(4245, 'S', 4245, 500, $this->marked());
        $this->script(function (string $access): void {
            if (str_ends_with($access, '/4245/stat') && !is_dir($this->directory.'/4246')) {
                $this->process(4246, 'S', 4246, 501, $this->marked());
                $this->process(4245, 'Z', 4245, 500, '');
            }
        });

        $scan = $this->scan();

        self::assertSame([4246 => 501], $scan->outsiders);
        self::assertFalse($scan->gone);
        self::assertSame(2, $this->listings);
    }

    // The ended pid is reused by a marked process before the next listing, so a listing that reads only new pids keeps the old ended finding and settles as gone.
    public function testAReusedPidOfAnEndedProcessIsReadAgainAsTheNewProcess(): void
    {
        $this->process(4245, 'Z', 4245, 500, '');
        $this->script(function (string $access): void {
            if ('listing' === $access && 2 === $this->listings) {
                $this->process(4245, 'S', 4245, 600, $this->marked());
            }
        });

        $scan = $this->scan();

        self::assertSame([4245 => 600], $scan->outsiders);
        self::assertFalse($scan->gone);
    }

    // It is alive at its status read and a zombie with an empty environment by its environment read, as the kernel shows a process that forked and exited in between.
    public function testAProcessThatEndsBetweenItsStatusAndEnvironmentReadsListsAgainForItsChild(): void
    {
        $this->process(4245, 'S', 4245, 500, '');
        $this->script(function (string $access): void {
            if (str_ends_with($access, '/4245/environ') && !is_dir($this->directory.'/4246')) {
                $this->process(4246, 'S', 4246, 501, $this->marked());
                $this->process(4245, 'Z', 4245, 500, '');
            }
        });

        $scan = $this->scan();

        self::assertSame([4246 => 501], $scan->outsiders);
        self::assertFalse($scan->gone);
    }

    // A zombie forces a second listing, which lacks the marked process, as a listing the table got wrong would.
    public function testAProcessALaterListingLacksKeepsItsFindingForTheRestOfTheScan(): void
    {
        $this->process(4245, 'Z', 4245, 500, '');
        $this->process(4246, 'S', 4246, 501, $this->marked());
        $this->script(function (string $access): void {
            if ('listing' === $access && 2 === $this->listings) {
                new Filesystem()->rename($this->directory.'/4246', $this->directory.'/hidden');
            }
        });

        $scan = $this->scan();

        self::assertSame([4246 => 501], $scan->outsiders);
        self::assertFalse($scan->gone);
    }

    public function testAZombieUnchangedSinceTheListingBeforeLetsTheScanSettle(): void
    {
        $this->process(4245, 'Z', 4245, 500, '');
        $this->script(static function (string $access): void {
        });

        $scan = $this->scan();

        self::assertTrue($scan->gone);
        self::assertSame(2, $this->listings);
    }

    // Each listing shows one more process that ended since the one before, as a host where processes keep ending, so no listing settles.
    public function testAScanWhoseListingsKeepShowingNewlyEndedProcessesStopsUnsettledAfterTenListings(): void
    {
        $this->script(function (string $access): void {
            if ('listing' === $access) {
                $this->process(4300 + $this->listings, 'Z', 4300 + $this->listings, 500 + $this->listings, '');
            }
        });

        $scan = $this->scan();

        self::assertFalse($scan->gone);
        self::assertSame(10, $this->listings);
    }

    public function testAZombieListedBeforeTheLaunchForcesNoFurtherListing(): void
    {
        $this->process(4245, 'Z', 4245, 500, '');
        $this->script(static function (string $access): void {
        });

        $scan = $this->scan([4245 => 500]);

        self::assertTrue($scan->gone);
        self::assertSame(1, $this->listings);
    }

    /**
     * @param array<int, int> $before
     */
    private function scan(array $before = []): DeployScan
    {
        $scan = new DeployProcessScan(
            new DeployProcessTable(ScriptedProcessTable::SCHEME.'://'.$this->directory),
            static fn (int $target, int $signal): int => 0,
        );

        return $scan->scan(new DeployLaunch(self::GROUP, 'marker', $before));
    }

    /**
     * @param Closure(string): void $then
     */
    private function script(Closure $then): void
    {
        ScriptedProcessTable::$before = function (string $access) use ($then): void {
            if ('listing' === $access) {
                ++$this->listings;
            }

            $then($access);
        };
    }

    private function marked(): string
    {
        return DeployProcesses::MARKER."=marker\0";
    }

    private function process(int $pid, string $state, int $group, int $startedAt, string $environment): void
    {
        if (!is_dir($this->directory.'/'.$pid)) {
            mkdir($this->directory.'/'.$pid);
        }

        file_put_contents($this->directory.'/'.$pid.'/stat', sprintf("%d (a b) %s 1 %d %d%s %d 0\n", $pid, $state, $group, $group, str_repeat(' 0', 15), $startedAt));
        file_put_contents($this->directory.'/'.$pid.'/environ', $environment);
    }
}
