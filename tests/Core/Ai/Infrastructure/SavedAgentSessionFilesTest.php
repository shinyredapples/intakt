<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Infrastructure\SavedAgentSessionFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(SavedAgentSessionFiles::class)]
final class SavedAgentSessionFilesTest extends TestCase
{
    private const string CUTOFF = '2026-11-01 00:00:00';

    private string $var;

    public function testASessionFileOfEitherCliLastChangedBeforeTheCutoffIsDeleted(): void
    {
        $old = [
            $this->file('claude-code/.claude/projects/-work/0b9c.jsonl', '-1 second'),
            $this->file('claude-code-team/.claude/projects/-work/0b9d.jsonl', '-1 day'),
            $this->file('codex/homes/team/sessions/2026/10/31/rollout-0b9e.jsonl', '-1 day'),
        ];

        $this->expire();

        self::assertSame([false, false, false], array_map(is_file(...), $old));
    }

    public function testASessionFileChangedAtTheCutoffOrLaterIsKept(): void
    {
        $kept = [
            $this->file('claude-code/.claude/projects/-work/0b9c.jsonl', '+0 seconds'),
            $this->file('codex/homes/team/sessions/2026/11/01/rollout-0b9e.jsonl', '+1 hour'),
        ];

        $this->expire();

        self::assertSame([true, true], array_map(is_file(...), $kept));
    }

    public function testALoginOrSettingNextToTheSessionsIsNeverDeleted(): void
    {
        $kept = [
            $this->file('codex/homes/team/auth.json', '-30 days'),
            $this->file('codex/logins/team/auth.json', '-30 days'),
            $this->file('claude-code/.claude.json', '-30 days'),
            $this->file('claude-code/.claude/settings.json', '-30 days'),
        ];

        $this->expire();

        self::assertSame([true, true, true, true], array_map(is_file(...), $kept));
    }

    public function testAnInstallWhereNoCliEverRanHasNothingToDelete(): void
    {
        $this->expire();

        self::assertDirectoryDoesNotExist($this->var.'/claude-code');
    }

    protected function setUp(): void
    {
        $this->var = sys_get_temp_dir().'/intakt-saved-sessions-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->var);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->var);
    }

    private function file(string $path, string $fromTheCutoff): string
    {
        $file = $this->var.'/'.$path;
        new Filesystem()->dumpFile($file, '{}');
        touch($file, $this->cutoff()->modify($fromTheCutoff)->getTimestamp());

        return $file;
    }

    private function cutoff(): DateTimeImmutable
    {
        return new MockClock(self::CUTOFF, 'UTC')->now();
    }

    private function expire(): void
    {
        new SavedAgentSessionFiles($this->var)->deleteLastChangedBefore($this->cutoff());
    }
}
