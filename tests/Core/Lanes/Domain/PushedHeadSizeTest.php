<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Domain\CarriedLines;
use Intakt\Core\Lanes\Domain\ChangeBlock;
use Intakt\Core\Lanes\Domain\EnclosingLines;
use Intakt\Core\Lanes\Domain\MarkdownCodeSpan;
use Intakt\Core\Lanes\Domain\MarkdownScope;
use Intakt\Core\Lanes\Domain\MarkdownVerbatim;
use Intakt\Core\Lanes\Domain\MatchingWork;
use Intakt\Core\Lanes\Domain\MovedLineBudget;
use Intakt\Core\Lanes\Domain\MovedLineMatch;
use Intakt\Core\Lanes\Domain\MovedLines;
use Intakt\Core\Lanes\Domain\PageSide;
use Intakt\Core\Lanes\Domain\PatchedFile;
use Intakt\Core\Lanes\Domain\PatchReader;
use Intakt\Core\Lanes\Domain\PushedHeadSize;
use Intakt\Core\Lanes\Domain\ShortestEdit;
use Intakt\Core\Lanes\Domain\WordDiffSize;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(PushedHeadSize::class)]
#[CoversClass(PatchReader::class)]
#[CoversClass(PatchedFile::class)]
#[CoversClass(PageSide::class)]
#[CoversClass(ChangeBlock::class)]
#[CoversClass(MovedLines::class)]
#[CoversClass(CarriedLines::class)]
#[CoversClass(MovedLineMatch::class)]
#[CoversClass(MovedLineBudget::class)]
#[CoversClass(EnclosingLines::class)]
#[CoversClass(MarkdownScope::class)]
#[CoversClass(MarkdownCodeSpan::class)]
#[CoversClass(MarkdownVerbatim::class)]
#[CoversClass(MatchingWork::class)]
#[CoversClass(WordDiffSize::class)]
#[CoversClass(ShortestEdit::class)]
final class PushedHeadSizeTest extends TestCase
{
    public function testCodeCountsTheCharactersOfItsRemovedAndAddedLinesAndNothingElse(): void
    {
        $patch = str_replace("@@ -1,1 +1,1 @@\n", "@@ -1,2 +1,2 @@\n an unchanged line that is long and never counted\n", self::fileDiff('src/Thing.php', ['old line'], ['new line here']));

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

    public function testOneRemovedCopyTakesOnlyOneAddedCopyOutWhateverPageHoldsTheOthers(): void
    {
        $paragraphs = array_map(static fn (int $n): string => str_pad((string) $n, 1001, 'ä', STR_PAD_LEFT), range(100, 199));
        $paragraphs = array_map(static fn (string $line): string => mb_substr($line.str_repeat('ö', 1001), 0, 1001), $paragraphs);
        $added = implode('', array_map(static fn (string $page): string => self::fileDiff($page, [], $paragraphs), ['docs/b.md', 'docs/c.md', 'docs/d.md']));
        $removed = self::fileDiff('docs/a.md', $paragraphs, []);

        self::assertSame(200_200, PushedHeadSize::ofPatch($removed.$added)->characters);
        self::assertSame(0, PushedHeadSize::ofPatch($removed.self::fileDiff('docs/b.md', [], $paragraphs))->characters);
    }

    public function testOneAddedCopyTakesOnlyOneRemovedCopyOutAcrossBlocksOfAPage(): void
    {
        $twoBlocks = str_replace("-between\n", " between\n", self::fileDiff('docs/a.md', ['same line', 'between', 'same line'], []));

        self::assertSame(8, PushedHeadSize::ofPatch($twoBlocks.self::fileDiff('docs/b.md', [], ['same line']))->characters);
    }

    public function testALinkTargetEditedInPlaceCountsAlsoWhenAnotherPageGetsTheSameEdit(): void
    {
        $edit = static fn (string $page): string => self::fileDiff($page, ['See [guide](old.md) now.'], ['See [guide](different.md) now.']);
        $counted = strlen('[guide](old.md)') + strlen('[guide](different.md)');

        self::assertSame($counted, PushedHeadSize::ofPatch($edit('docs/a.md'))->characters);
        self::assertSame(2 * $counted, PushedHeadSize::ofPatch($edit('docs/a.md').$edit('docs/b.md'))->characters);
    }

    #[TestWith(['Read items[0](old) first.', 'Read items[0](different) first.'])]
    #[TestWith(['Read `[guide](old)` first.', 'Read `[guide](different)` first.'])]
    #[TestWith(['Read `` a ` [guide](old)`` first.', 'Read `` a ` [guide](different)`` first.'])]
    #[TestWith(['Call run()[0](old) first.', 'Call run()[0](different) first.'])]
    #[TestWith(['Read \\[guide](old) first.', 'Read \\[guide](different) first.'])]
    #[TestWith(['See [guide](a.md "old") now.', 'See [guide](b.md "different") now.'])]
    public function testACodeSampleOrLinkTitleEditedOnAnotherPageIsNoMovedLine(string $old, string $new): void
    {
        $patch = self::fileDiff('docs/a.md', [$old], []).self::fileDiff('docs/b.md', [], [$new]);

        self::assertSame(mb_strlen(str_replace(' ', '', $old.$new)), PushedHeadSize::ofPatch($patch)->characters);
    }

    #[TestWith(['See [`Foo[0]`](old.md) and [b](#c).', 'See [`Foo[0]`](../new/page.md) and [b](page.md#c).'])]
    #[TestWith(['See `x[0]`, ([the page](old.md "Title")).', 'See `x[0]`, ([the page](../new/page.md "Title")).'])]
    #[TestWith(['![A diagram](old.svg)', '![A diagram](../new/diagram.svg)'])]
    public function testAMovedLineKeepsItsPartnerWhateverStandsBesideOrInsideItsRewrittenLinks(string $old, string $new): void
    {
        $patch = self::fileDiff('docs/a.md', [$old], []).self::fileDiff('docs/b.md', [], [$new]);

        self::assertSame(0, PushedHeadSize::ofPatch($patch)->characters);
    }

    #[TestWith(["~~~js\n", "\n~~~", 0])]
    #[TestWith(["- item\n\n  ```\n  ", "\n  ```", 10])]
    #[TestWith(["<div>\n", "\n</div>", 0])]
    #[TestWith(["Text.\n\n    ", '', 0])]
    #[TestWith(["Text `starts\n", "\nends` here.", 0])]
    public function testACodeSampleEditedWhileItsPageMovedCountsWholeOnBothPages(string $before, string $after, int $enclosing): void
    {
        $sample = str_repeat('example ', 15_000);
        [$old, $new] = ['const result = [fn](oldValue); // '.$sample, 'const result = [fn](newValue); // '.$sample];
        $page = static fn (string $line): array => explode("\n", $before.$line.$after);
        $patch = self::fileDiff('docs/a.md', $page($old), []).self::fileDiff('docs/b.md', [], $page($new));

        self::assertSame(mb_strlen(str_replace(' ', '', $old.$new)) + $enclosing, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testARewrittenLinkBesideACodeSampleStillCountsAsMoved(): void
    {
        $page = static fn (string $target): array => ['Text with `code`,', 'and [a link]('.$target.').', '', '~~~', 'sample', '~~~', '', 'See [the page]('.$target.').'];
        $patch = self::fileDiff('docs/a.md', $page('old.md'), []).self::fileDiff('docs/b.md', [], $page('../new/page.md'));

        self::assertSame(2 * strlen('~~~'), PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testAHeadingLikeLineInAnHtmlBlockLeavesTheRealHeadingAboveMovedTextInTheMeasure(): void
    {
        $context = ' # '.str_repeat('a', 100_001)."\n \n <div>\n # example\n </div>\n \n";
        $patch = "diff --git a/docs/a.md b/docs/a.md\n@@ -1,7 +1,6 @@\n".$context."-Moved paragraph.\n"
            ."diff --git a/docs/b.md b/docs/b.md\n@@ -1,6 +1,7 @@\n".$context."+Moved paragraph.\n";

        self::assertSame(2 * 100_002, PushedHeadSize::ofPatch($patch)->characters);
    }

    #[TestWith(["a/docs/my page.md\t", "b/docs/my page.md\t"])]
    #[TestWith(['"a/docs/\303\251.md"', '"b/docs/\303\251.md"'])]
    #[TestWith(["\"a/docs/a \\\"b\\\".md\"\t", "\"b/docs/a \\\"b\\\".md\"\t"])]
    #[TestWith(["a/docs/my page.md\t", '/dev/null'])]
    public function testAPageWhosePathGitTerminatesOrQuotesIsMeasuredAsProse(string $old, string $new): void
    {
        $kept = str_repeat('steady ', 16_700);
        $patch = sprintf("diff --git a/x b/x\nindex 1111111..2222222 100644\n--- %s\n+++ %s\n@@ -1,1 +1,1 @@\n-%sold\n+%snew\n", $old, $new, $kept, $kept);

        self::assertSame(6, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testHeadingsMovedWithTheTextUnderThemStayInTheMeasureOnBothPages(): void
    {
        $page = array_merge(...array_map(static fn (int $n): array => [sprintf('# Section %d %s', $n, str_repeat('a', 100)), 'Body '.$n], range(1, 2000)));
        $headings = mb_strlen(str_replace(' ', '', implode('', array_filter($page, static fn (string $line): bool => str_starts_with($line, '#')))));

        self::assertSame(2 * $headings, PushedHeadSize::ofPatch(self::fileDiff('docs/a.md', $page, []).self::fileDiff('docs/b.md', [], $page))->characters);
        self::assertGreaterThan(200_000, $headings);
    }

    public function testUnchangedLinesThatEncloseMovedTextCountOnThePageThatHoldsThem(): void
    {
        $old = "diff --git a/docs/a.md b/docs/a.md\n--- a/docs/a.md\n+++ b/docs/a.md\n@@ -1,6 +1,5 @@\n # Old\n \n - parent\n   text\n \n-  moved words\n";
        $new = "diff --git a/docs/b.md b/docs/b.md\n--- a/docs/b.md\n+++ b/docs/b.md\n@@ -1,3 +1,4 @@\n # Newer\n ## Sub\n \n+  moved words\n";

        self::assertSame(strlen('#Old-parent#Newer##Sub'), PushedHeadSize::ofPatch($old.$new)->characters);
    }

    public function testAMovedLineThatStartsWithAYearUnderAQuoteKeepsTheQuotesOpeningLineOnBothPages(): void
    {
        [$first, $second] = ['> '.str_repeat('a', 100_000), '> '.str_repeat('b', 100_000)];
        $patch = "diff --git a/docs/a.md b/docs/a.md\n@@ -1,2 +1,1 @@\n ".$first."\n-2026. More text\n"
            ."diff --git a/docs/b.md b/docs/b.md\n@@ -1,1 +1,2 @@\n ".$second."\n+2026. More text\n";

        self::assertSame(2 * 100_001, PushedHeadSize::ofPatch($patch)->characters);
        self::assertSame(0, PushedHeadSize::ofPatch(str_replace('2026.', '1.', $patch))->characters);
    }

    public function testALineMainAddedCountsOnBothSidesWhereverItStandsInMainsPatch(): void
    {
        $move = self::fileDiff('docs/a.md', ['Moved text.', '++ carried', '2026'], []).self::fileDiff('docs/b.md', [], ['Moved text.', '++ carried', '2026']);

        self::assertSame(2 * strlen('++carried2026'), PushedHeadSize::ofPatch($move, self::fileDiff('docs/c.md', ['Moved text.'], ['Another line.', '++ carried', '2026']))->characters);
        self::assertSame(2 * strlen('++carried'), PushedHeadSize::ofPatch($move, "@@ -0,0 +1,1 @@\n+++ carried")->characters);
    }

    public function testALineMainAddedOnAPageThatIsNotUtf8IsKnownByTheEscapesTheChangeShowsItWith(): void
    {
        $line = "caf\u{FFFD}{E9} opens";
        $move = self::fileDiff('docs/a.md', [$line], []).self::fileDiff('docs/b.md', [], [$line]);

        self::assertSame(0, PushedHeadSize::ofPatch($move)->characters);
        self::assertSame(2 * mb_strlen(str_replace(' ', '', $line)), PushedHeadSize::ofPatch($move, self::fileDiff('docs/a.md', [], ["caf\xE9 opens"]))->characters);
    }

    public function testAHugeLineMainAddedIsNeverCopiedForASmallChangeThatShowsAnEscape(): void
    {
        $move = self::fileDiff('docs/a.md', ["caf\u{FFFD}{E9}"], []).self::fileDiff('docs/b.md', [], ["caf\u{FFFD}{E9}"]);
        $mains = self::fileDiff('docs/c.md', [], [str_repeat("\xE9", 4_000_000), "caf\xE9"]);
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        self::assertSame(2 * 8, PushedHeadSize::ofPatch($move, $mains)->characters);
        self::assertLessThan(3_000_000, memory_get_peak_usage() - $before);
    }

    public function testALineMainAddedWithALongerLinkTargetThanTheWholeMovedLineCounts(): void
    {
        $move = self::fileDiff('docs/a.md', ['[a](b.md)'], []).self::fileDiff('docs/b.md', [], ['[a](c.md)']);
        $mains = static fn (int $bytes): string => self::fileDiff('docs/c.md', [], ['[a]('.str_repeat('d', $bytes - strlen('[a]()')).')']);

        self::assertSame([18, 0], [PushedHeadSize::ofPatch($move, $mains(10_000))->characters, PushedHeadSize::ofPatch($move, $mains(10_001))->characters]);
    }

    // A line that is text itself, one a page that is not text shows escaped and a plain one beside an escape, because main's line matches none of them in one form alone.
    #[TestWith(["caf\u{FFFD}{E9} opens", "caf\u{FFFD}{E9} opens", 'Moved text.'])]
    #[TestWith(["caf\u{FFFD}{EFBFBD} opens", "caf\u{FFFD} opens", 'Moved text.'])]
    #[TestWith(["caf\u{FFFD} opens", "caf\u{FFFD} opens", "\u{FFFD}{E9}"])]
    public function testALineMainAddedWithAReplacementCharacterIsKnownAsEitherPageShowsIt(string $shown, string $added, string $other): void
    {
        $move = self::fileDiff('docs/a.md', [$shown, $other], []).self::fileDiff('docs/b.md', [], [$shown, $other]);

        self::assertSame(2 * mb_strlen(str_replace(' ', '', $shown)), PushedHeadSize::ofPatch($move, self::fileDiff('docs/c.md', [], [$added]))->characters);
    }

    public function testAFileHeaderOfMainsPatchIsNoLineMainAdded(): void
    {
        $move = self::fileDiff('docs/a.md', ['++ b/docs/c.md'], []).self::fileDiff('docs/b.md', [], ['++ b/docs/c.md']);

        self::assertSame(0, PushedHeadSize::ofPatch($move, self::fileDiff('docs/d.md', [], ['Another line.']).self::fileDiff('docs/c.md', [], ['Another line.']))->characters);
    }

    public function testABlankLineMainAddedLeavesAMoveWithBlankLinesUncounted(): void
    {
        $move = self::fileDiff('docs/a.md', ['Moved text.', ''], []).self::fileDiff('docs/b.md', [], ['Moved text.', '']);

        self::assertSame(0, PushedHeadSize::ofPatch($move, self::fileDiff('docs/c.md', [], ['', 'Another line.']))->characters);
    }

    public function testARewrittenLinkCountsAsMovedOnlyOnALineShortEnoughToSearchForLinks(): void
    {
        $line = static fn (int $bytes, string $target): string => '[a]('.$target.')'.str_repeat('b', $bytes - strlen('[a]()'.$target));
        $move = static fn (int $bytes, string $old, string $new): string => self::fileDiff('docs/a.md', [$line($bytes, $old)], []).self::fileDiff('docs/b.md', [], [$line($bytes, $new)]);

        self::assertSame([0, 20_002, 0], [
            PushedHeadSize::ofPatch($move(10_000, 'old.md', 'new.md'))->characters,
            PushedHeadSize::ofPatch($move(10_001, 'old.md', 'new.md'))->characters,
            PushedHeadSize::ofPatch($move(10_001, 'old.md', 'old.md'))->characters,
        ]);
    }

    public function testAnEditedHeadingAboveMovedTextCountsWholeAndOnlyOnce(): void
    {
        $patch = self::fileDiff('docs/a.md', ['# The old title', 'moved words'], []).self::fileDiff('docs/b.md', [], ['# The new title', 'moved words']);

        self::assertSame(2 * strlen('#Theoldtitle'), PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testAPageWithoutMovedTextCountsNoHeadingAboveItsEdit(): void
    {
        $patch = "diff --git a/docs/a.md b/docs/a.md\n--- a/docs/a.md\n+++ b/docs/a.md\n@@ -1,2 +1,2 @@\n # Unchanged\n-old\n+newer\n";

        self::assertSame(3 + 5, PushedHeadSize::ofPatch($patch)->characters);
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

    public function testAChangeTooLargeToReadIsPastEveryLimit(): void
    {
        self::assertTrue(PushedHeadSize::tooLargeToRead()->isPast(PHP_INT_MAX));
    }

    public function testAHugeBlockOfProseIsStillMeasuredWithoutAMatchingTable(): void
    {
        $removed = implode(' ', array_map(static fn (int $n): string => 'a'.$n, range(1, 2500)));
        $added = implode(' ', array_map(static fn (int $n): string => 'b'.$n, range(1, 2500)));

        self::assertSame(strlen($removed) + strlen($added) - 2 * 2499, PushedHeadSize::ofPatch(self::fileDiff('docs/x.md', [$removed], [$added]))->characters);
    }

    public function testALongUnchangedMiddleBetweenTwoSmallEditsIsNotCharged(): void
    {
        $middle = str_repeat(' '.str_repeat('w', 50), 1999);

        self::assertSame(4, PushedHeadSize::ofPatch(self::fileDiff('docs/x.md', ['a'.$middle.' b'], ['c'.$middle.' d']))->characters);
    }

    public function testWordsAddedInFrontOfALongUnchangedMiddleLeaveItUncharged(): void
    {
        $words = static fn (string $prefix, int $count): string => implode(' ', array_map(static fn (int $n): string => sprintf('%s%04d', $prefix, $n), range(1, $count)));
        $kept = $words('k', 6000);

        self::assertSame(1500 * 5 + 2, PushedHeadSize::ofPatch(self::fileDiff('docs/x.md', ['a '.$kept.' b'], ['a '.$words('n', 1500).' '.$kept.' c']))->characters);
    }

    public function testMoreEditsThanOneSearchAllowsStillLeaveTheLaterUnchangedWordsUncharged(): void
    {
        $words = static fn (string $prefix, int $count): string => implode(' ', array_map(static fn (int $n): string => sprintf('%s%04d', $prefix, $n), range(1, $count)));
        $steady = str_repeat(' steady', 3000);

        self::assertSame(2 * 1500 * 5 + 2, PushedHeadSize::ofPatch(self::fileDiff('docs/x.md', [$words('o', 1500).$steady.' b'], [$words('n', 1500).$steady.' c']))->characters);
    }

    public function testMoreWordsAddedInFrontThanOneSearchAllowsLeaveTheUnchangedWordsAfterThemUncharged(): void
    {
        $words = static fn (string $prefix, int $count): string => implode(' ', array_map(static fn (int $n): string => sprintf('%s%04d', $prefix, $n), range(1, $count)));
        $kept = $words('k', 3000);
        [$short, $long] = [$kept.' b', $words('n', 3000).' '.$kept.' c'];

        self::assertSame(3000 * 5 + 2, PushedHeadSize::ofPatch(self::fileDiff('docs/x.md', [$short], [$long]))->characters);
        self::assertSame(3000 * 5 + 2, PushedHeadSize::ofPatch(self::fileDiff('docs/x.md', [$long], [$short]))->characters);
    }

    public function testEveryEditOfAFileCountsWithUnchangedLinesOrAMissingLineEndBetweenThem(): void
    {
        $patch = self::fileDiff('src/Thing.php', [], []).str_repeat("-old\n\\ No newline at end of file\n+newer\n kept\n", 3).'+last';

        self::assertSame(3 * (3 + 5) + 4, PushedHeadSize::ofPatch($patch)->characters);
    }

    public function testWordsLeftAfterTheAllowanceIsUsedUpCountAsChanged(): void
    {
        $work = new MatchingWork();
        $work->spend(10_000_000);

        self::assertSame(2 * 4 + 4, WordDiffSize::of(['a same b'], ['c same d'], $work));
    }

    public function testAPatchLongerThanTheCeilingIsNotReadAndMeasuresItsOwnLength(): void
    {
        $patch = str_replace("@@ -1,1 +1,1 @@\n", "@@ -1,2 +1,2 @@\n \n", self::fileDiff('src/Thing.php', ['old'], ['new']));
        $atTheCeiling = str_replace("\n \n", "\n ".str_repeat('u', 4_000_000 - strlen($patch))."\n", $patch);
        $aboveIt = str_replace("\n u", "\n uu", $atTheCeiling);

        self::assertSame([4_000_000, 6, 4_000_001], [strlen($atTheCeiling), PushedHeadSize::ofPatch($atTheCeiling)->characters, PushedHeadSize::ofPatch($aboveIt)->characters]);
    }

    public function testAPatchOfMoreLinesThanTheCeilingIsNotReadAndMeasuresItsOwnLength(): void
    {
        $patch = self::fileDiff('src/Thing.php', [], ['new']);
        $atTheCeiling = $patch.str_repeat(" \n", 250_000 - substr_count($patch, "\n"));

        self::assertSame([3, strlen($atTheCeiling) + 2], [PushedHeadSize::ofPatch($atTheCeiling)->characters, PushedHeadSize::ofPatch($atTheCeiling." \n")->characters]);
    }

    public function testNoLineCountsAsMovedOnceTheMarkdownScanUsedItsAllowanceUp(): void
    {
        $files = PatchReader::read(self::fileDiff('docs/a.md', ['A paragraph that moves.'], []).self::fileDiff('docs/b.md', [], ['A paragraph that moves.']));
        $spent = new MatchingWork();
        $spent->spend(10_000_000);

        self::assertSame([$files, false], [MovedLines::leftOut($files, CarriedLines::heldBy($files, ''), $spent), $files === MovedLines::leftOut($files, CarriedLines::heldBy($files, ''), new MatchingWork())]);
    }

    /**
     * @param list<string> $removed
     * @param list<string> $added
     */
    private static function fileDiff(string $path, array $removed, array $added): string
    {
        $lines = [...array_map(static fn (string $line): string => '-'.$line, $removed), ...array_map(static fn (string $line): string => '+'.$line, $added)];

        return sprintf("diff --git a/%1\$s b/%1\$s\nindex 1111111..2222222 100644\n--- a/%1\$s\n+++ b/%1\$s\n@@ -1,%2\$d +1,%3\$d @@\n%4\$s\n", $path, count($removed), count($added), implode("\n", $lines));
    }
}
