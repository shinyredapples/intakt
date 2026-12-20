<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Domain\ChangeBlock;
use Intakt\Core\Lanes\Domain\MovedLines;
use Intakt\Core\Lanes\Domain\PatchedFile;
use Intakt\Core\Lanes\Domain\PatchReader;
use Intakt\Core\Lanes\Domain\PushedHeadSize;
use Intakt\Core\Lanes\Domain\WordDiffSize;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PushedHeadSize::class)]
#[CoversClass(PatchReader::class)]
#[CoversClass(PatchedFile::class)]
#[CoversClass(ChangeBlock::class)]
#[CoversClass(MovedLines::class)]
#[CoversClass(WordDiffSize::class)]
final class PushedHeadSizeTest extends TestCase
{
    public function testCodeCountsTheCharactersOfItsRemovedAndAddedLinesAndNothingElse(): void
    {
        $patch = self::fileDiff('src/Thing.php', ['old line'], ['new line here'], ['an unchanged line that is long and never counted']);

        self::assertSame(8 + 13, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testACodeLineThatIsCommentedStillCountsAsCode(): void
    {
        $patch = self::fileDiff('src/Thing.php', [], ['// why this is so']);

        self::assertSame(17, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testMultibyteCharactersCountOnceEach(): void
    {
        $patch = self::fileDiff('src/Thing.php', [], ['äöü€']);

        self::assertSame(4, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testProseCountsOnlyTheWordsAWordDiffChangesInALongLine(): void
    {
        $line = str_repeat('steady words ', 40);
        $patch = self::fileDiff('README.md', [$line.'old'], [$line.'newer']);

        self::assertSame(3 + 5, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testAPlainTextFileCountsAsProseAnywhereInTheRepository(): void
    {
        $line = str_repeat('steady words ', 40);
        $patch = self::fileDiff('notes/todo.TXT', [$line.'a'], [$line.'bb']);

        self::assertSame(3, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testAHeadMixingCodeAndProseIsOneSumInCharacters(): void
    {
        $patch = self::fileDiff('src/Thing.php', [], ['12345']).self::fileDiff('docs/page.md', [], ['one two']);

        self::assertSame(5 + 6, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testADocumentationParagraphMovedToAnotherPageLeavesTheMeasureWithItsPartner(): void
    {
        $patch = self::fileDiff('docs/a.md', ['The moved paragraph stays as it is.', 'kept change'], [])
            .self::fileDiff('docs/b.md', [], ['The moved paragraph stays as it is.']);

        self::assertSame(10, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testAMovedLineWhoseOnlyDifferenceIsAnAdjustedLinkTargetStillCountsAsMoved(): void
    {
        $patch = self::fileDiff('docs/a.md', ['See [the page](old.md) now.'], [])
            .self::fileDiff('docs/b.md', [], ['See [the page](../new/page.md) now.']);

        self::assertSame(0, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testTwoIdenticalRemovedLinesNeedTwoAddedCopiesToBothLeaveTheMeasure(): void
    {
        $patch = self::fileDiff('docs/a.md', ['same line', 'same line'], [])
            .self::fileDiff('docs/b.md', [], ['same line']);

        self::assertSame(8, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testMovedCodeIsNeverTakenOutOfTheMeasure(): void
    {
        $patch = self::fileDiff('src/A.php', ['moved();'], []).self::fileDiff('src/B.php', [], ['moved();']);

        self::assertSame(16, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testAMovedLineOfProseOutsideDocsStillCounts(): void
    {
        $patch = self::fileDiff('README.md', ['moved words'], []).self::fileDiff('CONTRIBUTING.md', [], ['moved words']);

        self::assertSame(10 + 10, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testADeletedFileCountsUnderItsOwnPathAndABinaryFileCountsNothing(): void
    {
        $deleted = "diff --git a/docs/gone.md b/docs/gone.md\ndeleted file mode 100644\n--- a/docs/gone.md\n+++ /dev/null\n@@ -1,1 +0,0 @@\n-word\n";
        $binary = "diff --git a/logo.png b/logo.png\nBinary files a/logo.png and b/logo.png differ\n";

        self::assertSame(4, PushedHeadSize::ofPatch($deleted.$binary)->characters);
    }

    public function testAnEmptyPatchMeasuresNothing(): void
    {
        self::assertSame(0, PushedHeadSize::ofPatch('')->characters);
    }

    public function testAHeadAtTheLimitFitsAndOneCharacterAboveItDoesNot(): void
    {
        $size = new PushedHeadSize(200);

        self::assertSame([false, true], [$size->isPast(200), $size->isPast(199)]);
    }

    public function testAHugeBlockOfProseIsStillMeasuredWithoutAMatchingTable(): void
    {
        $removed = implode(' ', array_map(static fn (int $n): string => 'a'.$n, range(1, 2500)));
        $added = implode(' ', array_map(static fn (int $n): string => 'b'.$n, range(1, 2500)));

        self::assertSame(strlen($removed) + strlen($added) - 2 * 2499, PushedHeadSize::ofPatch(self::fileDiff('docs/x.md', [$removed], [$added]))->characters);
    }

    /**
     * @param list<string> $removed
     * @param list<string> $added
     * @param list<string> $context
     */
    private static function fileDiff(string $path, array $removed, array $added, array $context = []): string
    {
        $lines = array_map(static fn (string $line): string => ' '.$line, $context);
        $lines = [...$lines, ...array_map(static fn (string $line): string => '-'.$line, $removed), ...array_map(static fn (string $line): string => '+'.$line, $added)];

        return sprintf("diff --git a/%1\$s b/%1\$s\nindex 1111111..2222222 100644\n--- a/%1\$s\n+++ b/%1\$s\n@@ -1,%2\$d +1,%3\$d @@\n%4\$s\n", $path, count($removed), count($added), implode("\n", $lines));
    }
}
