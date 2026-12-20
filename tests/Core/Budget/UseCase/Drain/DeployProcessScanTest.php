<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Closure;
use Intakt\Core\Budget\UseCase\Drain\DeployLaunch;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessFinding;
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

    // The parent is a zombie by its read, as one that forked and exited after the listing; its child is in the next listing only, so a scan that trusts one listing misses it.
    public function testAChildOfAProcessThatEndedAfterTheListingIsFoundByTheSameScan(): void
    {
        $this->process(4245, 'S', 500);
        $this->mark(4245);
        $this->script(function (string $access): void {
            if (str_ends_with($access, '/4245/stat') && !is_dir($this->directory.'/4246')) {
                $this->process(4246, 'S', 501);
                $this->mark(4246);
                $this->process(4245, 'Z', 500);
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
        $this->process(4245, 'Z', 500);
        $this->script(function (string $access): void {
            if ('listing' === $access && 2 === $this->listings) {
                $this->process(4245, 'S', 600);
                $this->mark(4245);
            }
        });

        $scan = $this->scan();

        self::assertSame([4245 => 600], $scan->outsiders);
        self::assertFalse($scan->gone);
    }

    // A zombie forces a second listing, and before it the marked process forks and ends and an unrelated process takes its pid, so a listing that replaces the earlier finding settles as gone without seeing the child.
    public function testAPidReadAgainWithAnotherStartTimeKeepsTheEarlierLiveFindingAndListsAgain(): void
    {
        $this->process(4245, 'S', 500);
        $this->mark(4245);
        $this->process(4300, 'Z', 510);
        $this->script(function (string $access): void {
            if ('listing' === $access && 2 === $this->listings) {
                $this->process(4245, 'S', 700);
            }
        });

        $scan = $this->scan();

        self::assertSame([4245 => 500], $scan->outsiders);
        self::assertFalse($scan->gone);
        self::assertSame(3, $this->listings);
    }

    // A zombie forces a second listing; after it the marked process forks a marked child and clears its own environment with exec before its environment read, so a listing that replaces the earlier finding settles as gone without seeing the child.
    public function testAProcessThatLosesItsMarkerWithinTheScanKeepsItsEarlierLiveFinding(): void
    {
        $this->process(4245, 'S', 500);
        $this->mark(4245);
        $this->process(4300, 'Z', 510);
        $this->script(function (string $access): void {
            if (2 === $this->listings && str_ends_with($access, '/4245/environ') && !is_dir($this->directory.'/4246')) {
                file_put_contents($this->directory.'/4245/environ', '');
                $this->process(4246, 'S', 520);
                $this->mark(4246);
            }
        });

        $scan = $this->scan();

        self::assertSame([4245 => 500], $scan->outsiders);
        self::assertFalse($scan->gone);
        self::assertSame(2, $this->listings);
    }

    // The kernel shows a process that forked and exited between its status and environment reads as a zombie with an empty environment, so only the second status read shows it ended.
    public function testAProcessThatEndsBetweenItsStatusAndEnvironmentReadsListsAgainForItsChild(): void
    {
        $this->process(4245, 'S', 500);
        $this->script(function (string $access): void {
            if (str_ends_with($access, '/4245/environ') && !is_dir($this->directory.'/4246')) {
                $this->process(4246, 'S', 501);
                $this->mark(4246);
                $this->process(4245, 'Z', 500);
            }
        });

        $scan = $this->scan();

        self::assertSame([4246 => 501], $scan->outsiders);
        self::assertFalse($scan->gone);
    }

    // The zombie forces a second listing, and that listing lacks the marked process, so the test shows which listing the scan trusts.
    public function testAProcessALaterListingLacksKeepsItsFindingForTheRestOfTheScan(): void
    {
        $this->process(4245, 'Z', 500);
        $this->process(4246, 'S', 501);
        $this->mark(4246);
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
        $this->process(4245, 'Z', 500);
        $this->script(static function (string $access): void {
        });

        $scan = $this->scan();

        self::assertTrue($scan->gone);
        self::assertSame(2, $this->listings);
    }

    // Each listing shows one more process that ended since the one before, because a host where processes keep ending must not keep the scan listing forever.
    public function testAScanWhoseListingsKeepShowingNewlyEndedProcessesStopsUnsettledAfterTenListings(): void
    {
        $this->script(function (string $access): void {
            if ('listing' === $access) {
                $this->process(4300 + $this->listings, 'Z', 500 + $this->listings);
            }
        });

        $scan = $this->scan();

        self::assertFalse($scan->gone);
        self::assertSame(10, $this->listings);
    }

    public function testAZombieListedBeforeTheLaunchForcesNoFurtherListing(): void
    {
        $this->process(4245, 'Z', 500);
        $this->script(static function (string $access): void {
        });

        $scan = $this->scan([4245 => 500]);

        self::assertTrue($scan->gone);
        self::assertSame(1, $this->listings);
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/deploy-process-scan-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        stream_wrapper_register(ScriptedProcessTable::SCHEME, ScriptedProcessTable::class);
    }

    protected function tearDown(): void
    {
        ScriptedProcessTable::script(null);
        stream_wrapper_unregister(ScriptedProcessTable::SCHEME);
        new Filesystem()->remove($this->directory);
    }

    // Each process leads its own group and session, so only its marker can make it the deploy's.
    private function process(int $pid, string $state, int $startedAt): void
    {
        if (!is_dir($this->directory.'/'.$pid)) {
            mkdir($this->directory.'/'.$pid);
        }

        file_put_contents($this->directory.'/'.$pid.'/stat', sprintf("%d (a b) %s 1 %d %d%s 1 0 %d 0\n", $pid, $state, $pid, $pid, str_repeat(' 0', 13), $startedAt));
        file_put_contents($this->directory.'/'.$pid.'/environ', '');
    }

    private function mark(int $pid): void
    {
        file_put_contents($this->directory.'/'.$pid.'/environ', DeployProcesses::MARKER."=marker\0");
    }

    /**
     * @param Closure(string): void $then
     */
    private function script(Closure $then): void
    {
        ScriptedProcessTable::script(function (string $access) use ($then): void {
            if ('listing' === $access) {
                ++$this->listings;
            }

            $then($access);
        });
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
}
