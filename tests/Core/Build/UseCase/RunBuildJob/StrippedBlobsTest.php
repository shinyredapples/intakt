<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\UseCase\RunBuildJob\BlobStream;
use Intakt\Core\Build\UseCase\RunBuildJob\StrippedBlobs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(StrippedBlobs::class)]
#[CoversClass(BlobStream::class)]
final class StrippedBlobsTest extends TestCase
{
    private const string ID = 'f3366fdb39a6fa2260faf96c627905ee9b273a8d';

    public function testABlobSplitAcrossChunksHashesAsTheWholeBlob(): void
    {
        self::assertSame([hash('sha256', 'abcd')], new StrippedBlobs()->hashesOf([self::ID.' bl', "ob 4\nab", "cd\n"]));
    }

    public function testWrappingALineGivesTheSameHash(): void
    {
        self::assertSame($this->hashesOf("run(one, two);\n"), $this->hashesOf("run(one,\n    two);\n"));
    }

    public function testMovingALineChangesTheHash(): void
    {
        self::assertNotSame($this->hashesOf("added\none\n"), $this->hashesOf("one\nadded\n"));
    }

    public function testTwoBlobsGiveTwoHashesInOrder(): void
    {
        self::assertSame([hash('sha256', 'one'), hash('sha256', 'two')], new StrippedBlobs()->hashesOf([self::ID." blob 3\none\n".self::ID." blob 3\ntwo\n"]));
    }

    public function testABlobOfOnlyWhitespaceHashesAsNoBlob(): void
    {
        $blobs = new StrippedBlobs();

        self::assertSame([$blobs->hashOfNoBlob()], $blobs->hashesOf([self::ID." blob 3\n \n\t\n"]));
    }

    public function testAMissingObjectGivesNoHashes(): void
    {
        self::assertNull(new StrippedBlobs()->hashesOf([self::ID." missing\n"]));
    }

    public function testABlobCutShortGivesNoHashes(): void
    {
        self::assertNull(new StrippedBlobs()->hashesOf([self::ID." blob 10\nabc"]));
    }

    public function testAHeaderLongerThanGitWritesGivesNoHashes(): void
    {
        self::assertNull(new StrippedBlobs()->hashesOf([str_repeat('a', 89)]));
    }

    public function testTheLongestHeaderStillWaitsForItsEnd(): void
    {
        self::assertSame([hash('sha256', 'abc')], new StrippedBlobs()->hashesOf([str_repeat('a', 64).' blob 000000000000000003', "\nabc\n"]));
    }

    /**
     * @return list<string>|null
     */
    private function hashesOf(string $content): ?array
    {
        return new StrippedBlobs()->hashesOf([self::ID.' blob '.strlen($content)."\n".$content."\n"]);
    }
}
