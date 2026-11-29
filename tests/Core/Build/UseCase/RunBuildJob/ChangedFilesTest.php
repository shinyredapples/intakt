<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\UseCase\RunBuildJob\ChangedFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ChangedFiles::class)]
final class ChangedFilesTest extends TestCase
{
    private const string BEFORE = 'f3366fdb39a6fa2260faf96c627905ee9b273a8d';

    private const string AFTER = 'a6a14d4bf857c12b8641c4ad0f6c1d4d0a3c2b11';

    public function testAnEntrySplitAcrossChunksIsRead(): void
    {
        $entry = $this->entry('100644', 'src/a b.txt');

        self::assertSame([['src/a b.txt', self::BEFORE, self::AFTER]], new ChangedFiles()->in(str_split($entry, 7)));
    }

    public function testASubmodulePointerIsLeftOut(): void
    {
        self::assertSame([], new ChangedFiles()->in([$this->entry('160000', 'vendor/lib')]));
    }

    public function testAFieldThatIsNoEntryGivesNoFiles(): void
    {
        self::assertNull(new ChangedFiles()->in(["not an entry\0src.txt\0"]));
    }

    public function testOutputCutShortGivesNoFiles(): void
    {
        self::assertNull(new ChangedFiles()->in([substr($this->entry('100644', 'src.txt'), 0, -1)]));
    }

    public function testTenThousandFilesAreRead(): void
    {
        self::assertCount(10000, new ChangedFiles()->in([$this->entries(10000)]) ?? []);
    }

    public function testMoreThanTenThousandFilesGiveNoFiles(): void
    {
        self::assertNull(new ChangedFiles()->in([$this->entries(10001)]));
    }

    public function testAFieldLongerThanItsLimitGivesNoFiles(): void
    {
        self::assertNull(new ChangedFiles()->in($this->pathAcrossChunks(65537)));
    }

    public function testAFieldLongerThanItsLimitThatEndsInTheLastChunkGivesNoFiles(): void
    {
        $entry = $this->entry('100644', str_repeat('a', 65537));

        self::assertNull(new ChangedFiles()->in([substr($entry, 0, -2), substr($entry, -2)]));
    }

    public function testATrackedFileTurnedIntoASubmodulePointerReadsAsRemoved(): void
    {
        $entry = ':100644 160000 '.self::BEFORE.' '.self::AFTER." T\0slot.txt\0";

        self::assertSame([['slot.txt', self::BEFORE, str_repeat('0', 40)]], new ChangedFiles()->in([$entry]));
    }

    public function testFilesThatFillTheirRoomExactlyAreRead(): void
    {
        self::assertCount(1, new ChangedFiles()->in([$this->entry('100644', 'src.txt')], 256 + 7) ?? []);
    }

    public function testFilesBeyondTheirRoomGiveNoFiles(): void
    {
        self::assertNull(new ChangedFiles()->in([$this->entry('100644', 'src.txt')], 256 + 6));
    }

    public function testTheRoomLeftLessensByEachFileAndItsPath(): void
    {
        self::assertSame(1000 - 256 - 7, new ChangedFiles()->roomLeft([['src.txt', self::BEFORE, self::AFTER]], 1000));
    }

    public function testAFieldAtItsLimitStillWaitsForItsEnd(): void
    {
        self::assertCount(1, new ChangedFiles()->in($this->pathAcrossChunks(65536)) ?? []);
    }

    /**
     * @return list<string>
     */
    private function pathAcrossChunks(int $length): array
    {
        $entry = $this->entry('100644', str_repeat('a', $length));

        return [substr($entry, 0, -1), "\0"];
    }

    private function entry(string $mode, string $path): string
    {
        return ':'.$mode.' '.$mode.' '.self::BEFORE.' '.self::AFTER." M\0".$path."\0";
    }

    private function entries(int $count): string
    {
        return implode('', array_map(fn (int $file): string => $this->entry('100644', 'file-'.$file), range(1, $count)));
    }
}
