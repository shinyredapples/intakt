<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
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
        ScriptedProcessTable::$before = null;
        stream_wrapper_unregister(ScriptedProcessTable::SCHEME);
        new Filesystem()->remove($this->directory);
    }

    // The marked process ends and an unrelated one gets its pid between the first scan and its SIGTERM, which the group SIGTERM stands in for.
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

    // The marked process survives SIGTERM; once the grace has passed, the scan finds it again and its pid is reused right after its environment read, before its SIGKILL.
    public function testAnOutsiderWhosePidIsReusedBeforeItsSigkillIsNotSignaled(): void
    {
        $kill = new DateTimeImmutable('2026-12-20 10:00:01 UTC');
        $reused = false;
        ScriptedProcessTable::$before = function (string $access) use ($kill, &$reused): void {
            if ($reused || !str_ends_with($access, '/4245/environ') || $this->clock->now() < $kill) {
                return;
            }

            $reused = true;
            file_put_contents($this->directory.'/4245/stat', $this->stat(900));
            // The environment read under way still shows the marker; the next scan shows the new process's own.
            ScriptedProcessTable::$before = function (string $access): void {
                if (str_ends_with($access, '/4245/stat')) {
                    file_put_contents($this->directory.'/4245/environ', '');
                }
            };
        };

        $clean = $this->clean(static function (int $target, int $signal): void {
        });

        self::assertTrue($clean);
        self::assertSame([[4245, 15]], $this->signalsTo(4245));
    }

    // The marked process ignores every signal the cleanup may send, so no scan shows it gone before the deadline.
    public function testAnOutsiderThatOutlastsTheDeadlineEndsNotCleanedUp(): void
    {
        $clean = $this->clean(static function (int $target, int $signal): void {
        });

        self::assertFalse($clean);
        self::assertContains([4245, 9], $this->signals);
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
}
