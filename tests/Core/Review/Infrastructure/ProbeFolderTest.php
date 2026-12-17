<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Infrastructure\ProbeFolder;
use Intakt\Core\Review\Infrastructure\ReviewProbes;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SplFileObject;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBus;

#[CoversClass(ProbeFolder::class)]
#[UsesClass(ReviewProbes::class)]
#[UsesClass(Fence::class)]
#[UsesClass(JobInput::class)]
#[UsesClass(JobProbes::class)]
#[UsesClass(ProbeBudget::class)]
final class ProbeFolderTest extends TestCase
{
    private string $folder = '';

    public function testTheFolderBesideTheHeldFileHoldsACopyOfTheToolAndIsMountedWhereTheScriptLooks(): void
    {
        $probes = ProbeFolder::beside($this->held(), new JobProbes(), $this->tool());

        self::assertEquals([new JobInput($this->folder.'/probes-1.d', ProbeFolder::MOUNTED_AT)], $probes->inputs());
        self::assertSame("console.log('tool');\n", new Filesystem()->readFile($this->folder.'/probes-1.d/'.ProbeFolder::TOOL_FILE));
        self::assertSame([$this->folder.'/probes-1.d', $this->folder.'/probes-1'], $probes->paths());
    }

    public function testTheFolderComesAfterTheEmptySlotsTheScriptReadsByPosition(): void
    {
        $probes = ProbeFolder::beside($this->held(), new JobProbes(), $this->tool());

        self::assertSame(['/input/login', '', '', ProbeFolder::MOUNTED_AT], $probes->lastArguments(['/input/login']));
        self::assertSame(['', 'diff.txt', '/input/reader.mjs', ProbeFolder::MOUNTED_AT], $probes->lastArguments(['', 'diff.txt', '/input/reader.mjs']));
    }

    public function testAJobWithoutProbesMakesNoHeldFile(): void
    {
        $none = ProbeFolder::for(null, static fn (): SplFileObject => self::fail('A held file was made.'), $this->tool());

        self::assertSame([], $none->paths());
    }

    public function testAJobWithProbesMakesItsHeldFile(): void
    {
        $probes = ProbeFolder::for(new JobProbes(), $this->held(...), $this->tool());

        self::assertSame([$this->folder.'/probes-1.d', $this->folder.'/probes-1'], $probes->paths());
    }

    public function testAJobWithoutProbesGetsNoFolderNoArgumentAndNoWatcher(): void
    {
        $none = ProbeFolder::none();

        self::assertSame([], $none->inputs());
        self::assertSame(['/input/login'], $none->lastArguments(['/input/login']));
        self::assertNull($none->watcher(new ReviewProbes(new MessageBus()), new MockClock('2026-12-12 10:00:00')->now(), new MockClock(), static fn (string $text): string => $text));
        self::assertSame([], $none->paths());
    }

    public function testAFolderThatCannotBeMadeRemovesTheHeldFileAndFails(): void
    {
        new Filesystem()->dumpFile($this->folder.'/probes-1.d', 'a file where the folder goes');
        $held = $this->held();

        try {
            ProbeFolder::beside($held, new JobProbes(), $this->tool());
            self::fail('The folder was made.');
        } catch (IOException) {
            self::assertFileDoesNotExist($this->folder.'/probes-1');
        }
    }

    public function testTheSweepRemovesTheFolderOfAProbeFileAndNoFolderForAnotherInput(): void
    {
        self::assertSame(
            ['/prompts/review-1.md', '/prompts/probes-2', '/prompts/login-3', '/prompts/probes-2.d'],
            ProbeFolder::withFoldersOf(['/prompts/review-1.md', '/prompts/probes-2', '/prompts/login-3']),
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-probe-folder-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder);
    }

    #[Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function held(): SplFileObject
    {
        new Filesystem()->dumpFile($this->folder.'/probes-1', ProbeFolder::HELD);

        return new SplFileObject($this->folder.'/probes-1');
    }

    private function tool(): string
    {
        new Filesystem()->dumpFile($this->folder.'/tool.mjs', "console.log('tool');\n");

        return $this->folder.'/tool.mjs';
    }
}
