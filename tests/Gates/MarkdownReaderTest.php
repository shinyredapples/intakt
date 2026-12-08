<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\FencedCodeBlocks;
use Intakt\Gates\MarkdownCodeBlocks;
use Intakt\Gates\MarkdownCommentReading;
use Intakt\Gates\MarkdownComments;
use Intakt\Gates\MarkdownContainers;
use Intakt\Gates\MarkdownDelimiterRow;
use Intakt\Gates\MarkdownFencePosition;
use Intakt\Gates\MarkdownHeadingReading;
use Intakt\Gates\MarkdownLineKind;
use Intakt\Gates\MarkdownLineKinds;
use Intakt\Gates\MarkdownListIndents;
use Intakt\Gates\MarkdownPage;
use Intakt\Gates\MarkdownParagraph;
use Intakt\Gates\MarkdownReader;
use Intakt\Gates\MarkdownReadFailure;
use Intakt\Gates\MarkdownSetextHeadings;
use Intakt\Gates\MarkdownSummary;
use Intakt\Gates\MarkdownSummaryReader;
use Intakt\Gates\MarkdownTextLines;
use Intakt\Gates\MarkdownWords;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(MarkdownReader::class)]
#[CoversClass(MarkdownReadFailure::class)]
#[CoversClass(MarkdownCodeBlocks::class)]
#[CoversClass(MarkdownCommentReading::class)]
#[CoversClass(MarkdownTextLines::class)]
#[CoversClass(MarkdownFencePosition::class)]
#[CoversClass(MarkdownListIndents::class)]
#[UsesClass(MarkdownDelimiterRow::class)]
#[UsesClass(FencedCodeBlocks::class)]
#[UsesClass(MarkdownPage::class)]
#[UsesClass(MarkdownParagraph::class)]
#[UsesClass(MarkdownLineKind::class)]
#[UsesClass(MarkdownLineKinds::class)]
#[UsesClass(MarkdownHeadingReading::class)]
#[UsesClass(MarkdownComments::class)]
#[UsesClass(MarkdownContainers::class)]
#[UsesClass(MarkdownSummary::class)]
#[UsesClass(MarkdownSummaryReader::class)]
#[UsesClass(MarkdownSetextHeadings::class)]
#[UsesClass(MarkdownWords::class)]
final class MarkdownReaderTest extends TestCase
{
    private string $root;

    public function testItReadsOnePagePerMarkdownFileUnderDocsAndTheReadmeWithItsWordCount(): void
    {
        $pages = $this->reader()->pages($this->root, ['src/README.md', 'docs/user/guide.md', 'docs/notes.txt', 'README.md']);

        self::assertSame(['README.md', 'docs/user/guide.md'], array_map(static fn (MarkdownPage $page): string => $page->path, $pages));
        self::assertSame([4, 2], array_map(static fn (MarkdownPage $page): int => $page->words(), $pages));
    }

    public function testFencedCodeIsNotCounted(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/fenced.md', "Before.\n\n```php\necho 'not counted';\n```\n\nAfter.\n");

        $page = $this->reader()->pages($this->root, ['docs/fenced.md'])[0];

        self::assertSame(['Before.', 'After.'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
    }

    public function testFencedCodeNestedInAListIsNotCounted(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/listed.md', "- Item.\n  - Nested.\n    ```\n    code words\n    ```\n\nAfter.\n");

        $page = $this->reader()->pages($this->root, ['docs/listed.md'])[0];

        self::assertSame(['Item.', 'Nested.', 'After.'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
        self::assertSame(3, $page->words());
    }

    public function testAFourSpaceFenceOutsideAListIsIndentedCodeAndBlanksNothingAfterIt(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/indented.md', "Before.\n\n    ```\n    code\n\nAfter.\n");

        $page = $this->reader()->pages($this->root, ['docs/indented.md'])[0];

        self::assertSame(['Before.', 'After.'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
    }

    public function testAnUnclosedFenceInANestedListItemEndsWithTheList(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/unclosed.md', "- Item.\n  - Nested.\n    ```\n    code words\n\nAfter.\n");

        $page = $this->reader()->pages($this->root, ['docs/unclosed.md'])[0];

        self::assertSame(['Item.', 'Nested.', 'After.'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
    }

    public function testAnUnclosedFenceIndentedPastTheItemsContentEndsWithTheList(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/deeper.md', "- Item.\n    ```\n    code\n\nAfter words here.\n");

        $page = $this->reader()->pages($this->root, ['docs/deeper.md'])[0];

        self::assertSame(['Item.', 'After words here.'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
    }

    public function testAFenceOpenedOnTheListMarkerLineIsNotCounted(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/marker.md', "- ```\n  code words\n  ```\n\nAfter.\n");

        $page = $this->reader()->pages($this->root, ['docs/marker.md'])[0];

        self::assertSame(['After.'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
        self::assertSame(1, $page->words());
    }

    public function testAFenceIndentedAfterAMarkerThatContinuesAParagraphIsText(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/continued.md', "prose words\n2. more words\n    ```\n    code inside fence\n    ```\n");

        $page = $this->reader()->pages($this->root, ['docs/continued.md'])[0];

        self::assertSame(8, $page->words());
        self::assertSame(['prose words 2. more words ``` code inside fence ```'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
    }

    public function testAFenceAtTheStartOfALineAfterProseOpens(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/after.md', "Prose.\n```\ncode\n```\nAfter.\n");

        $page = $this->reader()->pages($this->root, ['docs/after.md'])[0];

        self::assertSame(['Prose.', 'After.'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
    }

    public function testAFirstItemAfterProseMayHoldAFence(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/first.md', "Prose.\n1. ~~~\n   code\n   ~~~\n\nAfter.\n");

        $page = $this->reader()->pages($this->root, ['docs/first.md'])[0];

        self::assertSame(['Prose.', 'After.'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
    }

    public function testALaterNumberAfterATableHeadingOrBlankLineMayHoldAFence(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/blocks.md', "| A |\n2. ~~~\n   code\n   ~~~\n\n# Title\n2. ~~~\n   code\n   ~~~\n\nText.\n\n2. ~~~\n   code\n   ~~~\n\nAfter.\n");

        $page = $this->reader()->pages($this->root, ['docs/blocks.md'])[0];

        self::assertSame(['Text.', 'After.'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
    }

    public function testAFencedBlockBeforeTheInShortHeadingMeansTheSummaryDoesNotOpenThePage(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/example.md', "# Title\n\n```\nexample\n```\n\n## In short\nSummary.\n");

        $page = $this->reader()->pages($this->root, ['docs/example.md'])[0];

        self::assertFalse($page->summary()?->opensPage);
    }

    public function testAFenceInsideACommentOpensNoCodeBlock(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/commented.md', "<!--\n```\n-->\n## In short\n\nSummary.\n");

        $page = $this->reader()->pages($this->root, ['docs/commented.md'])[0];

        self::assertEquals(new MarkdownSummary(1, true), $page->summary());
    }

    public function testAFenceInsideACommentOpenedOnAListMarkerOpensNoCodeBlock(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/item.md', "## In short\n\n- <!--\n  ```\n  -->\n\nSeen.\n\n## Details\nBody.\n");

        $page = $this->reader()->pages($this->root, ['docs/item.md'])[0];

        self::assertEquals(new MarkdownSummary(1, true), $page->summary());
    }

    public function testAFenceAfterTheLineThatClosesACommentOpensACodeBlockForTheSummary(): void
    {
        $blanked = new MarkdownCodeBlocks(new FencedCodeBlocks(), new MarkdownListIndents())->blanked(['<!--', '```', 'first', '--> <!--', '```', 'second', '-->', '```', '', 'After.']);

        self::assertSame(['<!--', '```', 'first', '--> <!--', '', '', '', '', '', 'After.'], $blanked);
    }

    public function testAFenceInsideACommentIsMeasuredByTheLimitsAsBeforeTheSummaryRule(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/commented.md', "<!--\n```\n-->\n```\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/commented.md'])[0];

        self::assertSame([[0, 81], 81], [array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()), $page->words()]);
    }

    public function testATabAfterAQuoteMarkerIsMeasuredByTheLimitsAsBeforeTheSummaryRule(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/tab.md', ">\t  ".trim(str_repeat('body ', 81)).'');

        $page = $this->reader()->pages($this->root, ['docs/tab.md'])[0];

        self::assertSame([[81], 81], [array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()), $page->words()]);
    }

    public function testATabAfterAQuoteMarkerStillCountsToTheNextTabStopInTheSummary(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/tab.md', "## In short\n\nSeen.\n\n>\t  code words\n");

        $page = $this->reader()->pages($this->root, ['docs/tab.md'])[0];

        self::assertEquals(new MarkdownSummary(1, true), $page->summary());
    }

    public function testACommentClosedAndReopenedOnItsOpeningLineHidesNoFenceAfterIt(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/reopened.md', "<!-- a --> <!--\n```\nhidden\n-->\n```\n\nAfter.\n");

        $page = $this->reader()->pages($this->root, ['docs/reopened.md'])[0];

        self::assertSame(['<!-- a --> <!--', 'After.'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
    }

    #[DataProvider('commentsClosedOnTheirOpeningLine')]
    public function testAnEmptyCommentClosedOnItsOpeningLineHidesNoFence(string $opener): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/short.md', $opener."\n```\n-->\n```\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/short.md'])[0];

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function commentsClosedOnTheirOpeningLine(): array
    {
        return ['<!-->' => ['<!-->'], '<!--->' => ['<!--->'], '<!---->' => ['<!---->']];
    }

    public function testACommentReopenedOnItsClosingLineHidesNoFenceOnTheNextLine(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/next.md', "<!--\n--> text <!--\n```\n-->\n```\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/next.md'])[0];

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testACommentReopenedOnItsClosingLineEndsAtTheNextBlankLine(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/blank.md', "<!--\n--> text <!--\n\n```\n-->\n```\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/blank.md'])[0];

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testACommentClosedAndReopenedOnAListMarkerHidesTheFenceAfterIt(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/marker.md', "- <!-- a --> <!--\n  ```\n  hidden\n  -->\n\n## In short\n\nSummary.\n\n## Details\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/marker.md'])[0];

        self::assertEquals(new MarkdownSummary(1, false), $page->summary());
        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testAFenceAfterAClosedCommentStillOpensACodeBlock(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/closed.md', "<!-- note -->\n```\nhidden code\n```\n\nAfter.\n");

        $page = $this->reader()->pages($this->root, ['docs/closed.md'])[0];

        self::assertSame(['<!-- note -->', 'After.'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
    }

    public function testAListMarkerOnAnIndentedCodeLineOpensNoCommentThatWouldReadTheNextFenceBackward(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/indented.md', "    - <!--\n\n```\n-->\n```\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/indented.md'])[0];

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testATopLevelFenceAfterAListEndsTheListSoTheIndentedHeadingAfterItIsThePagesOwn(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/fenced.md', "## In short\n\n- Summary.\n\n```\ncode\n```\n\n  ## Details\n\n".trim(str_repeat('body ', 61))."\n\n".trim(str_repeat('more ', 60)));

        $page = $this->reader()->pages($this->root, ['docs/fenced.md'])[0];

        self::assertSame(1, $page->summary()?->words);
    }

    public function testAFenceInsideAListItemKeepsTheItemOpenSoTheHeadingAfterItBelongsToTheItem(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/item.md', "## In short\n\n- Summary.\n\n  ```\n  code\n  ```\n\n  ## Details\n\nMore words here.\n");

        $page = $this->reader()->pages($this->root, ['docs/item.md'])[0];

        self::assertSame(4, $page->summary()?->words);
    }

    public function testAMarkerOnACodeLineAfterAWideItemLeavesTheItemSoItOpensNoComment(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/wide.md', "12345. Item.\n\n    - <!--\n\n```\n-->\n```\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/wide.md'])[0];

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testAMarkerFourColumnsDeepRightAfterAWideItemsTextContinuesThatTextSoItOpensNoComment(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/lazy.md', "12345. Item.\n    - <!--\n\n```\n-->\n```\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/lazy.md'])[0];

        self::assertSame([1, 81], array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testAMarkerAtTheWideItemsContentStillStartsAnItemThatOpensAComment(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/wide.md', "## In short\n\n12345. Item.\n\n       - <!--\n\n         ```\n         -->\n         Seen.\n\nAfter.\n");

        $page = $this->reader()->pages($this->root, ['docs/wide.md'])[0];

        self::assertEquals(new MarkdownSummary(3, true), $page->summary());
    }

    public function testACommentOpenedOnAListMarkerEndsWithItsItemSoATopLevelFenceAfterItOpensACodeBlock(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/item.md', "- <!--\n\n```\n-->\n```\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/item.md'])[0];

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testACommentOpenedOnANestedMarkerEndsWithItsItemSoATopLevelFenceAfterItOpensACodeBlock(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/nested.md', "- a\n  - <!--\n\n```\n-->\n```\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/nested.md'])[0];

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testACommentOpenedInAQuoteEndsWithTheQuoteSoAFenceAfterItOpensACodeBlock(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/quoted.md', "> <!--\n\n```\n-->\n```\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/quoted.md'])[0];

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testATopLevelQuoteAfterAListEndsTheListSoADeepMarkerAfterTheQuoteOpensNoComment(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/quote.md', "- Item.\n> Aside.\n    - <!--\n\n```\n-->\n```\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/quote.md'])[0];

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testACommentAfterNestedMarkersOpensInTheInnermostItemSoAFenceInsideItOpensNoCodeBlock(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/nested.md', "## In short\n\n- - <!--\n    ```\n    -->\n\n    ".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/nested.md'])[0];

        self::assertEquals(new MarkdownSummary(81, true), $page->summary());
    }

    public function testACommentAfterNestedMarkersIsABlockCommentSoItHidesItsLinesFromTheSummary(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/nested.md', "## In short\n\n- - <!--\n\n    Hidden words.\n    -->\n\n## Details\n");

        $page = $this->reader()->pages($this->root, ['docs/nested.md'])[0];

        self::assertSame(0, $page->summary()?->words);
    }

    public function testACommentAfterNestedMarkersEndsWithTheInnerItemSoTheTextAfterItCountsAsSummaryWords(): void
    {
        $words = trim(str_repeat('word ', 60));
        new Filesystem()->dumpFile($this->root.'/docs/nested.md', "## In short\n\nBrief.\n\n- - <!--\n    hidden\n  {$words}\n  -->\n\n{$words}\n\n## Details\n");

        $page = $this->reader()->pages($this->root, ['docs/nested.md'])[0];

        self::assertSame(121, $page->summary()?->words);
    }

    public function testAHeadingIndentedToTheInnerItemOfNestedMarkersHoldsNoSummaryWords(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/nested.md', "## In short\n\n- - ### Heading\n      ### Another heading\n\n## Details\n");

        $page = $this->reader()->pages($this->root, ['docs/nested.md'])[0];

        self::assertSame(0, $page->summary()?->words);
    }

    public function testACommentAfterATabbedMarkerStaysInsideTheItemSoTheParagraphOutsideItIsMeasured(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/tabbed.md', "-\t<!--\n\n  ```\n  -->\n  ```\n\n  ".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/tabbed.md'])[0];

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testAHeadingIndentedTwoColumnsAfterATabbedMarkerIsThePagesOwnHeadingAndEndsTheSummary(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/tabbed.md', "## In short\n\n-\tBrief.\n\n  ## Details\n\n".trim(str_repeat('word ', 120))."\n");

        $page = $this->reader()->pages($this->root, ['docs/tabbed.md'])[0];

        self::assertSame(1, $page->summary()?->words);
    }

    public function testATabAfterANestedMarkerCountsItsColumnsFromTheStartOfTheLine(): void
    {
        self::assertSame([3, 8], new MarkdownListIndents()->contentIndents("-  -\tBrief."));
    }

    public function testACommentTwoColumnsInUnderAnEmptyTabbedMarkerStaysInsideTheItemSoTheParagraphOutsideItIsMeasured(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/empty.md', "-\t\n  <!--\n\n```\n-->\n```\n\n".trim(str_repeat('body ', 81))."\n");

        $page = $this->reader()->pages($this->root, ['docs/empty.md'])[0];

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testACarriageReturnAfterAnEmptyTabbedMarkerStillLeavesTheItemEmptySoTheParagraphOutsideItIsMeasured(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/crlf.md', "-\t\r\n  <!--\r\n\r\n```\r\n-->\r\n```\r\n\r\n".trim(str_repeat('body ', 81))."\r\n");

        $page = $this->reader()->pages($this->root, ['docs/crlf.md'])[0];

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testALoneCarriageReturnEndsALineAsCommonMarkReadsIt(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/cr.md', "## In short\r\rThree summary words.\r\r## Details\r");

        $page = $this->reader()->pages($this->root, ['docs/cr.md'])[0];

        self::assertSame(3, $page->summary()?->words);
    }

    public function testAMarkerWithNoContentPutsItsContentOneColumnPastTheMarkerWhateverTheGap(): void
    {
        self::assertSame([2, 2, 2], array_map(new MarkdownListIndents()->contentIndent(...), ["-\t", '-   ', '-']));
    }

    public function testAMarkerFourColumnsDeepRightAfterAWideItemsTextHidesNoSummaryParagraphs(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/lazy.md', "## In short\n\n12345. Brief.\n    - <!--\n\n".trim(str_repeat('word ', 60))."\n\n".trim(str_repeat('word ', 60))."\n\n## Details\n");

        $page = $this->reader()->pages($this->root, ['docs/lazy.md'])[0];

        self::assertSame(121, $page->summary()?->words);
    }

    public function testAFenceOpenedOnASiblingMarkerStartsAnItemThatHoldsTheHeadingAfterIt(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/sibling.md', "## In short\n\n- Brief.\n- ```\n  code\n  ```\n\n  ## Item heading\n\n".trim(str_repeat('first ', 60))."\n\n".trim(str_repeat('second ', 60))."\n");

        $page = $this->reader()->pages($this->root, ['docs/sibling.md'])[0];

        self::assertSame(121, $page->summary()?->words);
    }

    public function testAHeadingLessIndentedThanTheFencedItemsContentIsThePagesOwn(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/sibling.md', "## In short\n\n- Brief.\n-   ```\n    code\n    ```\n\n  ## Page heading\n\nMore words here.\n");

        $page = $this->reader()->pages($this->root, ['docs/sibling.md'])[0];

        self::assertSame(1, $page->summary()?->words);
    }

    public function testATopLevelCommentRightAfterAListItemEndsTheListSoTheIndentedHeadingIsThePagesOwn(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/comment.md', "## In short\n\n- Brief.\n<!-- note -->\n  ## Page heading\n\n".trim(str_repeat('first ', 60))."\n\n".trim(str_repeat('second ', 60))."\n");

        $page = $this->reader()->pages($this->root, ['docs/comment.md'])[0];

        self::assertSame(1, $page->summary()?->words);
    }

    public function testACommentIndentedToTheItemsContentKeepsTheItemOpenSoTheHeadingBelongsToIt(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/comment.md', "## In short\n\n- Brief.\n  <!-- note -->\n  ## Item heading\n\nMore words here.\n");

        $page = $this->reader()->pages($this->root, ['docs/comment.md'])[0];

        self::assertSame(4, $page->summary()?->words);
    }

    public function testAListItemLineInsideAFenceStartsNoItem(): void
    {
        new Filesystem()->dumpFile($this->root.'/docs/inside.md', "- Item.\n  ```\n  - not an item\n  more code\n  ```\n\nAfter.\n");

        $page = $this->reader()->pages($this->root, ['docs/inside.md'])[0];

        self::assertSame(['Item.', 'After.'], array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $page->paragraphs()));
    }

    public function testAMissingPageFailsTheReader(): void
    {
        $this->expectExceptionObject(new MarkdownReadFailure('cannot read docs/gone.md'));

        $this->reader()->pages($this->root, ['docs/gone.md']);
    }

    public function testAnUnreadablePageFailsTheReader(): void
    {
        new Filesystem()->chmod($this->root.'/docs/user/guide.md', 0o000);

        $this->expectExceptionObject(new MarkdownReadFailure('cannot read docs/user/guide.md'));

        $this->reader()->pages($this->root, ['docs/user/guide.md']);
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/markdown-reader-'.bin2hex(random_bytes(6));
        new Filesystem()->dumpFile($this->root.'/README.md', "# Intakt\n\nA loop runner.\n");
        new Filesystem()->dumpFile($this->root.'/docs/user/guide.md', "Two words.\n");
        new Filesystem()->dumpFile($this->root.'/docs/notes.txt', "Not Markdown.\n");
        new Filesystem()->dumpFile($this->root.'/src/README.md', "Not measured.\n");
    }

    protected function tearDown(): void
    {
        new Filesystem()->chmod($this->root, 0o755, recursive: true);
        new Filesystem()->remove($this->root);
    }

    private function reader(): MarkdownReader
    {
        return new MarkdownReader(new MarkdownCodeBlocks(new FencedCodeBlocks(), new MarkdownListIndents()));
    }
}
