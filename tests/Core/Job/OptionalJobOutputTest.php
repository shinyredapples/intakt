<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputFile;
use Intakt\Core\Job\Contract\JobOutputRefused;
use Intakt\Core\Job\Infrastructure\JobOutputDirectories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(JobOutputDirectories::class)]
#[CoversClass(JobOutput::class)]
#[UsesClass(JobOutputFile::class)]
#[UsesClass(JobOutputRefused::class)]
final class OptionalJobOutputTest extends TestCase
{
    private const string OPTIONAL = 'notes.log';

    private string $folder = '';

    // Both orders of writing, because a folder may list its entries in the order they were made.
    public function testAnOptionalFileOneByteTooLongIsLeftOutWhicheverFileWasWrittenFirst(): void
    {
        foreach ([[self::OPTIONAL => 11, 'bundle' => JobOutputDirectories::MAX_BYTES - 10], ['bundle' => JobOutputDirectories::MAX_BYTES - 10, self::OPTIONAL => 11]] as $sizes) {
            $output = $this->whenTheOutputHolds($sizes);

            self::assertSame([['bundle'], self::OPTIONAL], [$this->namesOf($output), $output->leftOut]);
            self::assertSame(JobOutputDirectories::MAX_BYTES - 10, strlen((string) $output->contents('bundle')));
        }
    }

    public function testAnOptionalFileThatReachesExactlyTheLimitIsHandedBackInItsPlace(): void
    {
        $output = $this->whenTheOutputHolds([self::OPTIONAL => 10, 'bundle' => JobOutputDirectories::MAX_BYTES - 11, 'result' => 1]);

        self::assertSame([['bundle', self::OPTIONAL, 'result'], null], [$this->namesOf($output), $output->leftOut]);
        self::assertSame(10, strlen((string) $output->contents(self::OPTIONAL)));
    }

    public function testAnOutputNamedLikeANumberKeepsItsNameBesideAnOptionalFile(): void
    {
        file_put_contents($this->folder.'/42', 'x');

        $output = $this->whenTheOutputHolds([self::OPTIONAL => 1]);

        self::assertSame(['42', self::OPTIONAL], $this->namesOf($output));
    }

    public function testAnOptionalFileTooLargeByItselfIsLeftOutWithoutBeingRead(): void
    {
        // Sparse and far above the memory limit, so reading it would end the process instead of failing this test.
        $output = $this->whenTheOutputHolds([self::OPTIONAL => 4 * 1024 * 1024 * 1024, 'bundle' => 1]);

        self::assertSame([['bundle'], self::OPTIONAL], [$this->namesOf($output), $output->leftOut]);
    }

    public function testAnOptionalFileThatGrowsPastTheLimitAfterItsSizeWasCheckedIsLeftOut(): void
    {
        SwappedOutputFiles::register();

        try {
            $root = SwappedOutputFiles::SCHEME.'://grown';
            $output = new JobOutputDirectories($root)->read($root.'/build-1', 'usage.log');
        } finally {
            SwappedOutputFiles::unregister();
        }

        self::assertSame([[], 'usage.log'], [$this->namesOf($output), $output->leftOut]);
    }

    public function testAnOptionalFileBeyondTheMostEntriesIsLeftOut(): void
    {
        $output = $this->whenTheOutputHolds([self::OPTIONAL => 1, ...$this->files(JobOutputDirectories::MAX_FILES)]);

        self::assertSame([JobOutputDirectories::MAX_FILES, self::OPTIONAL], [count($output->files()), $output->leftOut]);
    }

    public function testAnOptionalFileThatIsTheLastEntryAllowedIsHandedBack(): void
    {
        $output = $this->whenTheOutputHolds([self::OPTIONAL => 1, ...$this->files(JobOutputDirectories::MAX_FILES - 1)]);

        self::assertSame([JobOutputDirectories::MAX_FILES, null], [count($output->files()), $output->leftOut]);
    }

    public function testMoreEntriesThanTheLimitBesideAnOptionalFileAreStillRefused(): void
    {
        $this->expectExceptionObject(JobOutputRefused::tooMany(JobOutputDirectories::MAX_FILES));

        $this->whenTheOutputHolds([self::OPTIONAL => 1, ...$this->files(JobOutputDirectories::MAX_FILES + 1)]);
    }

    public function testAFileOverTheLimitIsStillRefusedWhenOnlyAnotherOneIsOptional(): void
    {
        $this->expectExceptionObject(JobOutputRefused::tooLarge('bundle', JobOutputDirectories::MAX_BYTES));

        $this->whenTheOutputHolds([self::OPTIONAL => 1, 'bundle' => JobOutputDirectories::MAX_BYTES + 1]);
    }

    public function testALinkInTheOptionalFilesPlaceIsStillRefused(): void
    {
        symlink('/', $this->folder.'/'.self::OPTIONAL);

        $this->expectExceptionObject(JobOutputRefused::notAPlainFile(self::OPTIONAL));

        $this->whenTheOutputHolds(['bundle' => 1]);
    }

    public function testALinkInTheOptionalFilesPlaceBeyondTheMostEntriesIsStillRefused(): void
    {
        symlink('/', $this->folder.'/'.self::OPTIONAL);

        $this->expectExceptionObject(JobOutputRefused::notAPlainFile(self::OPTIONAL));

        $this->whenTheOutputHolds($this->files(JobOutputDirectories::MAX_FILES));
    }

    public function testAFolderInTheOptionalFilesPlaceBeyondTheMostEntriesIsStillRefused(): void
    {
        mkdir($this->folder.'/'.self::OPTIONAL);

        $this->expectExceptionObject(JobOutputRefused::notAPlainFile(self::OPTIONAL));

        $this->whenTheOutputHolds($this->files(JobOutputDirectories::MAX_FILES));
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-optional-output-'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    /**
     * @param array<string, int> $sizes
     */
    private function whenTheOutputHolds(array $sizes): JobOutput
    {
        foreach ($sizes as $name => $bytes) {
            new Filesystem()->remove($this->folder.'/'.$name);
            $file = fopen($this->folder.'/'.$name, 'w');
            self::assertNotFalse($file);
            ftruncate($file, max(0, $bytes));
            fclose($file);
        }

        return new JobOutputDirectories($this->folder)->read($this->folder, self::OPTIONAL);
    }

    /**
     * @return array<string, int>
     */
    private function files(int $count): array
    {
        return array_fill_keys(array_map(static fn (int $file): string => sprintf('file-%04d', $file), range(1, $count)), 0);
    }

    /**
     * @return list<string>
     */
    private function namesOf(JobOutput $output): array
    {
        return array_map(static fn (JobOutputFile $file): string => $file->name, $output->files());
    }
}
