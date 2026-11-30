<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use ErrorException;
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

    private string $outside;

    /** @var list<string> */
    private array $locked = [];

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

    public function testAVarFolderReachedThroughALinkStillHasItsSessionsExpired(): void
    {
        $old = $this->file('claude-code/.claude/projects/-work/0b9c.jsonl', '-1 day');
        $linkedVar = dirname($this->var).'/linked-var';
        symlink($this->var, $linkedVar);

        new SavedAgentSessionFiles($linkedVar)->deleteLastChangedBefore($this->cutoff());

        self::assertFileDoesNotExist($old);
    }

    public function testAVarPathWithPatternCharactersExpiresOnlyItsOwnSessions(): void
    {
        $patterned = dirname($this->var).'/var[a]';
        $sibling = dirname($this->var).'/vara';
        $own = $patterned.'/codex/homes/team/sessions/rollout-0b9e.jsonl';
        $other = $sibling.'/codex/homes/team/sessions/rollout-0b9e.jsonl';

        foreach ([$own, $other] as $file) {
            new Filesystem()->dumpFile($file, '{}');
            touch($file, $this->cutoff()->modify('-1 day')->getTimestamp());
        }

        new SavedAgentSessionFiles($patterned)->deleteLastChangedBefore($this->cutoff());

        self::assertSame([false, true], [is_file($own), is_file($other)]);
    }

    public function testASessionFolderThatLinksOutsideTheStoreIsNotEmptied(): void
    {
        $outside = $this->outsideFile('notes/0b9c.jsonl');
        $this->link('claude-code/.claude/projects', $this->outside.'/notes');

        $this->expire();

        self::assertFileExists($outside);
    }

    public function testAHomeThatLinksOutsideTheStoreIsNotEmptied(): void
    {
        $outside = $this->outsideFile('home/sessions/rollout-0b9e.jsonl');
        $this->link('codex/homes/team', $this->outside.'/home');

        $this->expire();

        self::assertFileExists($outside);
    }

    public function testAFolderInsideTheSessionsThatLinksOutsideIsNotEntered(): void
    {
        $outside = $this->outsideFile('notes/0b9c.jsonl');
        $this->file('claude-code/.claude/projects/-work/0b9d.jsonl', '-1 day');
        $this->link('claude-code/.claude/projects/-elsewhere', $this->outside.'/notes');

        $this->expire();

        self::assertFileExists($outside);
    }

    public function testALinkedFileInsideTheSessionsLosesOnlyItsLink(): void
    {
        $outside = $this->outsideFile('notes/0b9c.jsonl');
        $this->file('claude-code/.claude/projects/-work/0b9d.jsonl', '-1 day');
        $link = $this->link('claude-code/.claude/projects/-work/0b9c.jsonl', $outside);

        $this->expire();

        self::assertSame([true, false], [is_file($outside), is_link($link)]);
    }

    public function testAHomesFolderThatCannotBeListedIsSkippedAndTheOtherSessionsStillExpire(): void
    {
        $old = $this->file('claude-code/.claude/projects/-work/0b9c.jsonl', '-1 day');
        $this->lock('codex/homes', 0o111);

        $this->expireWithWarningsAsErrors();

        self::assertFileDoesNotExist($old);
    }

    public function testASessionFolderThatCannotBeListedIsSkippedAndTheOtherSessionsStillExpire(): void
    {
        $old = $this->file('claude-code/.claude/projects/-work/0b9c.jsonl', '-1 day');
        $this->lock('codex/homes/team/sessions', 0o111);

        $this->expireWithWarningsAsErrors();

        self::assertFileDoesNotExist($old);
    }

    public function testAFolderInsideTheSessionsThatCannotBeEnteredIsSkippedAndTheOtherSessionsStillExpire(): void
    {
        $old = $this->file('codex/homes/team/sessions/2026/10/31/rollout-0b9e.jsonl', '-1 day');
        $this->file('claude-code/.claude/projects/-locked/0b9c.jsonl', '-1 day');
        $this->lock('claude-code/.claude/projects/-locked', 0o000);

        $this->expireWithWarningsAsErrors();

        self::assertFileDoesNotExist($old);
    }

    public function testASessionFolderWhoseEntriesCannotBeReachedIsSkippedAndTheOtherSessionsStillExpire(): void
    {
        $old = $this->file('claude-code/.claude/projects/-work/0b9c.jsonl', '-1 day');
        $this->file('codex/homes/team/sessions/rollout-0b9e.jsonl', '-1 day');
        $this->lock('codex/homes/team/sessions', 0o444);

        $this->expireWithWarningsAsErrors();

        self::assertFileDoesNotExist($old);
    }

    public function testAFolderInsideTheSessionsWhoseEntriesCannotBeReachedIsSkippedAndTheOtherSessionsStillExpire(): void
    {
        $old = $this->file('codex/homes/team/sessions/2026/10/31/rollout-0b9e.jsonl', '-1 day');
        $this->file('claude-code/.claude/projects/-locked/0b9c.jsonl', '-1 day');
        $this->lock('claude-code/.claude/projects/-locked', 0o444);

        $this->expireWithWarningsAsErrors();

        self::assertFileDoesNotExist($old);
    }

    protected function setUp(): void
    {
        $name = sys_get_temp_dir().'/intakt-saved-sessions-'.bin2hex(random_bytes(6));
        $this->var = $name.'/var';
        $this->outside = $name.'/outside';
        new Filesystem()->mkdir([$this->var, $this->outside]);
    }

    protected function tearDown(): void
    {
        foreach ($this->locked as $folder) {
            chmod($folder, 0o700);
        }

        new Filesystem()->remove(dirname($this->var));
    }

    private function lock(string $path, int $mode): void
    {
        $folder = $this->var.'/'.$path;
        new Filesystem()->mkdir($folder);
        chmod($folder, $mode);
        $this->locked[] = $folder;

        if (is_readable($folder) && is_executable($folder)) {
            self::markTestSkipped('This user can list and enter a folder without the permission bits, so the case cannot be set up.');
        }
    }

    private function outsideFile(string $path): string
    {
        $file = $this->outside.'/'.$path;
        new Filesystem()->dumpFile($file, '{}');
        touch($file, $this->cutoff()->modify('-30 days')->getTimestamp());

        return $file;
    }

    private function link(string $path, string $target): string
    {
        $link = $this->var.'/'.$path;
        new Filesystem()->mkdir(dirname($link));
        symlink($target, $link);

        return $link;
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

    // The application's error handler turns a warning into an exception, which would stop the expiry of the other stores.
    private function expireWithWarningsAsErrors(): void
    {
        set_error_handler(static function (int $severity, string $message): never {
            throw new ErrorException($message, 0, $severity);
        });

        try {
            $this->expire();
        } finally {
            restore_error_handler();
        }
    }
}
