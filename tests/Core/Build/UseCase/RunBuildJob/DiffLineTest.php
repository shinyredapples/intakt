<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\UseCase\RunBuildJob\DiffLine;
use Intakt\Core\Build\UseCase\RunBuildJob\DiffLineMode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DiffLine::class)]
#[UsesClass(DiffLineMode::class)]
final class DiffLineTest extends TestCase
{
    public function testALineSplitAcrossChunksHashesAsTheWholeLine(): void
    {
        self::assertSame($this->hashOf("+one two\n"), $this->hashOf('+o', 'ne t', "wo\n"));
    }

    public function testAnIndexLineSplitAcrossChunksIsLeftOut(): void
    {
        self::assertSame($this->hashOf("+one\n"), $this->hashOf('ind', "ex 1234567..89abcde 100644\n+one\n"));
    }

    public function testAHunkHeaderIsLeftOut(): void
    {
        self::assertSame($this->hashOf("+one\n"), $this->hashOf("@@ -1 +1 @@\n+one\n"));
    }

    public function testANoNewlineMarkIsLeftOut(): void
    {
        self::assertSame($this->hashOf("+one\n"), $this->hashOf("+one\n\\ No newline at end of file\n"));
    }

    public function testAnAddedOrRemovedBlankLineIsLeftOut(): void
    {
        self::assertSame($this->hashOf("+one\n"), $this->hashOf("+one\n+  \n-\t\n"));
    }

    public function testWhitespaceInsideALineIsLeftOut(): void
    {
        self::assertSame($this->hashOf("+one two\n"), $this->hashOf("+ one  two \t\n"));
    }

    public function testAChangedContentLineChangesTheHash(): void
    {
        self::assertNotSame($this->hashOf("+one\n"), $this->hashOf("+two\n"));
    }

    public function testAShortContentLineIsKept(): void
    {
        self::assertNotSame($this->hashOf(''), $this->hashOf("+x\n"));
    }

    private function hashOf(string ...$chunks): string
    {
        $context = hash_init('sha256');
        $line = DiffLine::begun();

        foreach ($chunks as $chunk) {
            $line = $line->fed($context, $chunk);
        }

        $line->fed($context, "\n");

        return hash_final($context);
    }
}
