<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Closure;
use Intakt\Core\Budget\UseCase\Drain\DeployGroupCleanup;
use Intakt\Core\Budget\UseCase\Drain\DeployLaunch;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessScan;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\ScriptedProcessTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(DeployGroupCleanup::class)]
#[CoversClass(DeployProcessScan::class)]
final class DeployGroupCleanupTest extends TestCase
{
    private const int GROUP = 4000;

    private const int ESRCH = 3;

    private string $directory;

    private MockClock $clock;

    /**
     * @var list<array{int, int}>
     */
    private array $signals = [];

    // The group SIGTERM goes out between the first scan and the outsider's own SIGTERM, so reusing the pid there forces that order.
    public function testAnOutsiderWhosePidIsReusedBeforeItsSigtermIsNotSignaled(): void
    {
        $clean = $this->clean(function (int $target, int $signal): void {
            if (-self::GROUP === $target && 15 === $signal) {
                $this->outsider(900, '');
            }
        });

        self::assertTrue($clean);
        self::assertSame([], $this->signalsTo(4245));
    }

    // The marked process survives SIGTERM, so a scan after the grace finds it again; its pid is reused right after that scan's environment read, because only then does the scan already hold it while its SIGKILL is still to go.
    public function testAnOutsiderWhosePidIsReusedBeforeItsSigkillIsNotSignaled(): void
    {
        $kill = $this->clock->now()->modify('+1 second');
        ScriptedProcessTable::script(function (string $access) use ($kill): void {
            if (!str_ends_with($access, '/4245/environ') || $this->clock->now() < $kill) {
                return;
            }

            file_put_contents($this->directory.'/4245/stat', $this->stat(900));
            // The environment read under way must still show the marker, so the new process's own environment is written only at the next read.
            ScriptedProcessTable::script(function (string $access): void {
                if (str_ends_with($access, '/4245/stat')) {
                    file_put_contents($this->directory.'/4245/environ', '');
                }
            });
        });

        $clean = $this->clean(static function (int $target, int $signal): void {
        });

        self::assertTrue($clean);
        self::assertSame([[4245, 15]], $this->signalsTo(4245));
    }

    // The group's SIGTERM finds it gone while the marked process outside it still runs, so every later round would signal a number an unrelated group may take by then.
    public function testAGroupASignalFoundGoneGetsNoFurtherSignal(): void
    {
        $clean = $this->clean(static function (int $target, int $signal): void {
        });

        self::assertFalse($clean);
        self::assertSame([[-self::GROUP, 15]], $this->signalsTo(-self::GROUP));
    }

    // The marked process ignores every signal the cleanup may send, so no scan shows it gone before the deadline.
    public function testAnOutsiderThatOutlastsTheDeadlineEndsNotCleanedUp(): void
    {
        $clean = $this->clean(static function (int $target, int $signal): void {
        });

        self::assertFalse($clean);
        self::assertContains([4245, 9], $this->signals);
    }

    // The group's SIGTERM finds it gone, so the session's number may be free; right then an unrelated process leads a new session under that number from a group of its own, and the marked process keeps the cleanup going past the grace, when every outsider gets SIGKILL.
    public function testAProcessInASessionThatTookTheNumberAfterTheGroupWasFoundGoneIsNotSignaled(): void
    {
        $clean = $this->clean(function (int $target, int $signal): void {
            if (-self::GROUP === $target && 15 === $signal) {
                $this->process(4301, $this->stat(950, 4301, self::GROUP), '');
            }
        });

        self::assertFalse($clean);
        self::assertSame([], $this->signalsTo(4301));
    }

    // The member of the session with a cleared environment is found before the group's SIGTERM finds the group gone, so it is the deploy's and still gets SIGKILL after the grace.
    public function testASessionMemberFoundBeforeTheGroupWasFoundGoneStillGetsSigkill(): void
    {
        $this->process(4302, $this->stat(600, 4302, self::GROUP), '');

        $clean = $this->clean(static function (int $target, int $signal): void {
        });

        self::assertFalse($clean);
        self::assertSame([4302, 15], $this->signalsTo(4302)[0]);
        self::assertContains([4302, 9], $this->signalsTo(4302));
    }

    // The marked process's main thread ended with pthread_exit while a second thread runs, so its status line shows Z with two threads until its SIGKILL ends them.
    public function testAMultithreadedOutsiderWhoseMainThreadExitedIsSignaledBeforeTheSuccess(): void
    {
        file_put_contents($this->directory.'/4245/stat', $this->stat(
            500,
            state: 'Z',
            threads: 2,
        ));

        $clean = $this->clean(function (int $target, int $signal): void {
            if (4245 === $target && 9 === $signal) {
                new Filesystem()->remove($this->directory.'/4245');
            }
        });

        self::assertTrue($clean);
        self::assertSame([[4245, 15], [4245, 9]], $this->signalsTo(4245));
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/deploy-group-cleanup-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        stream_wrapper_register(ScriptedProcessTable::SCHEME, ScriptedProcessTable::class);
        $this->clock = new MockClock('2026-12-20 10:00:00 UTC');
        $this->outsider(500, DeployProcesses::MARKER."=marker\0");
    }

    protected function tearDown(): void
    {
        ScriptedProcessTable::script(null);
        stream_wrapper_unregister(ScriptedProcessTable::SCHEME);
        new Filesystem()->remove($this->directory);
    }

    // The outsider leads its own session and group, so only its marker makes it the deploy's.
    private function outsider(int $startedAt, string $environment): void
    {
        $this->process(4245, $this->stat($startedAt), $environment);
    }

    private function process(int $pid, string $stat, string $environment): void
    {
        if (!is_dir($this->directory.'/'.$pid)) {
            mkdir($this->directory.'/'.$pid);
        }

        file_put_contents($this->directory.'/'.$pid.'/stat', $stat);
        file_put_contents($this->directory.'/'.$pid.'/environ', $environment);
    }

    // Each process leads its own group; field 20 is the thread count.
    private function stat(int $startedAt, int $pid = 4245, int $session = 4245, string $state = 'S', int $threads = 1): string
    {
        return sprintf("%d (a b) %s 1 %d %d%s %d 0 %d 0\n", $pid, $state, $pid, $session, str_repeat(' 0', 13), $threads, $startedAt);
    }

    /**
     * @param Closure(int, int): void $then
     */
    private function clean(Closure $then): bool
    {
        $cleanup = new DeployGroupCleanup(
            $this->clock,
            ScriptedProcessTable::SCHEME.'://'.$this->directory,
            function (int $target, int $signal) use ($then): int {
                $this->signals[] = [$target, $signal];
                $then($target, $signal);

                return -self::GROUP === $target ? self::ESRCH : 0;
            },
        );

        return $cleanup->clean(new DeployLaunch(self::GROUP, 'marker', []));
    }

    /**
     * @return list<array{int, int}>
     */
    private function signalsTo(int $pid): array
    {
        return array_values(array_filter($this->signals, static fn (array $sent): bool => $pid === $sent[0] && 0 !== $sent[1]));
    }
}
