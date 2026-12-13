<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Infrastructure\ProbeFolder;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SplFileObject;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ProbeFolder::class)]
#[UsesClass(JobInput::class)]
#[UsesClass(JobProbes::class)]
#[UsesClass(ProbeBudget::class)]
final class ProbeFolderTest extends TestCase
{
    private string $folder = '';

    public function testTheFolderBesideTheHeldFileHoldsACopyOfTheToolAndIsMountedWhereTheScriptLooks(): void
    {
        $probes = ProbeFolder::beside($this->held(), new JobProbes(), $this->tool(), new Filesystem());

        self::assertSame(ProbeFolder::MOUNTED_AT, $probes->input()->containerPath);
        self::assertSame("console.log('tool');\n", new Filesystem()->readFile($probes->input()->hostPath.'/'.ProbeFolder::TOOL_FILE));
        self::assertSame([$this->folder.'/probes-1', $this->folder.'/probes-1.d'], $probes->paths());
    }

    public function testAFolderThatCannotBeMadeRemovesTheHeldFileAndFails(): void
    {
        new Filesystem()->dumpFile($this->folder.'/probes-1.d', 'a file where the folder goes');
        $held = $this->held();

        try {
            ProbeFolder::beside($held, new JobProbes(), $this->tool(), new Filesystem());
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
