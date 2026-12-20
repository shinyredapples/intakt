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

    // Its pid could be reused by an unrelated process between any read and kill(2), so the marked process gets no signal at all and holds the cleanup until the deadline.
    public function testAnOutsiderIsNeverSignaledAndALiveOneEndsNotCleanedUp(): void
    {
        $clean = $this->clean(static function (int $target, int $signal): void {
        });

        self::assertFalse($clean);
        self::assertSame([], $this->signalsTo(4245));
        self::assertContains([-self::GROUP, 9], $this->signals);
    }

    // The group SIGTERM goes out right after the first scan found the outsider, so ending it there forces an outsider that ends on its own while the cleanup waits.
    public function testAnOutsiderThatEndsOnItsOwnBeforeTheDeadlineLetsTheCleanupSucceed(): void
    {
        $clean = $this->clean(function (int $target, int $signal): void {
            if (-self::GROUP === $target && 15 === $signal) {
                file_put_contents($this->directory.'/4245/stat', str_replace(' S ', ' Z ', $this->stat(500)));
            }
        });

        self::assertTrue($clean);
        self::assertSame([], $this->signalsTo(4245));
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
        if (!is_dir($this->directory.'/4245')) {
            mkdir($this->directory.'/4245');
        }

        file_put_contents($this->directory.'/4245/stat', $this->stat($startedAt));
        file_put_contents($this->directory.'/4245/environ', $environment);
    }

    private function stat(int $startedAt): string
    {
        return sprintf("4245 (a b) S 1 4245 4245%s %d 0\n", str_repeat(' 0', 15), $startedAt);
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
