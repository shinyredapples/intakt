<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\MarkdownComments;
use Intakt\Gates\MarkdownContainers;
use Intakt\Gates\MarkdownDelimiterRow;
use Intakt\Gates\MarkdownHeadingReading;
use Intakt\Gates\MarkdownLineKind;
use Intakt\Gates\MarkdownLineKinds;
use Intakt\Gates\MarkdownListIndents;
use Intakt\Gates\MarkdownPage;
use Intakt\Gates\MarkdownParagraph;
use Intakt\Gates\MarkdownSetextHeadings;
use Intakt\Gates\MarkdownSummary;
use Intakt\Gates\MarkdownSummaryReader;
use Intakt\Gates\MarkdownWords;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MarkdownPage::class)]
#[CoversClass(MarkdownLineKind::class)]
#[CoversClass(MarkdownLineKinds::class)]
#[CoversClass(MarkdownHeadingReading::class)]
#[CoversClass(MarkdownListIndents::class)]
#[CoversClass(MarkdownDelimiterRow::class)]
#[CoversClass(MarkdownComments::class)]
#[CoversClass(MarkdownContainers::class)]
#[CoversClass(MarkdownSummaryReader::class)]
#[CoversClass(MarkdownSetextHeadings::class)]
#[CoversClass(MarkdownWords::class)]
#[UsesClass(MarkdownParagraph::class)]
#[UsesClass(MarkdownSummary::class)]
final class MarkdownPageTest extends TestCase
{
    public function testEachParagraphCarriesItsWordsAndItsKey(): void
    {
        $paragraphs = $this->page('A paragraph of prose.', '', 'Another one.')->paragraphs();

        self::assertSame(['A paragraph of prose.', 'Another one.'], $this->texts($paragraphs));
        self::assertSame([4, 2], array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $paragraphs));
        self::assertSame('f99aa4efdc8bdf01', $paragraphs[0]->key());
    }

    public function testARewrappedParagraphKeepsItsKey(): void
    {
        $wrapped = $this->page('A paragraph', '  of prose.')->paragraphs();

        self::assertSame('f99aa4efdc8bdf01', $wrapped[0]->key());
    }

    public function testOnlyTokensWithALetterOrADigitCountAsWords(): void
    {
        self::assertSame(3, $this->page('A - b | c')->paragraphs()[0]->words);
    }

    public function testEachListItemIsAParagraphOfItsOwnWithoutItsMarker(): void
    {
        $paragraphs = $this->page('- one two', '  continued', '1. three')->paragraphs();

        self::assertSame(['one two continued', 'three'], $this->texts($paragraphs));
    }

    public function testAnOrderedItemThatStartsAtOneInterruptsAParagraph(): void
    {
        self::assertSame(['prose', 'foo', 'bar'], $this->texts($this->page('prose', '1. foo', '2. bar')->paragraphs()));
    }

    public function testALaterNumberOrAnEmptyItemContinuesTheParagraph(): void
    {
        self::assertSame(['prose 2. more *'], $this->texts($this->page('prose', '2. more', '*')->paragraphs()));
    }

    public function testALaterNumberInsideAnItemsTextContinuesThatText(): void
    {
        self::assertSame(['item 2. more', 'next'], $this->texts($this->page('- item', '  2. more', '- next')->paragraphs()));
    }

    public function testALaterNumberAfterABlankLineStartsAnItem(): void
    {
        self::assertSame(['prose', 'more'], $this->texts($this->page('prose', '', '2. more')->paragraphs()));
    }

    public function testThePageWordsCountHeadingsTablesAndProseButNotCode(): void
    {
        $page = $this->page('# Title here', '', '| a | b |', '|---|---|', '', 'Some prose.', '', '    code not counted');

        self::assertSame(6, $page->words());
    }

    public function testASummaryRightAfterThePageTitleOpensThePage(): void
    {
        $summary = $this->page('## Title', '', '### In short', '', 'One two three.', '', '## Next', 'More.')->summary();

        self::assertEquals(new MarkdownSummary(3, true), $summary);
    }

    public function testASummaryUnderALaterHeadingIsReadButDoesNotOpenThePage(): void
    {
        $summary = $this->page('## Title', '', 'Intro first.', '', '### In short', '', 'One two.')->summary();

        self::assertEquals(new MarkdownSummary(2, false), $summary);
    }

    public function testAFencedBlockBetweenTheTitleAndTheInShortHeadingMeansTheSummaryDoesNotOpenThePage(): void
    {
        $page = new MarkdownPage('docs/page.md', ['# Title', '', '', '', '', '', '## In short', 'Summary.'], [2 => '```', 3 => 'example', 4 => '```']);

        self::assertEquals(new MarkdownSummary(1, false), $page->summary());
    }

    public function testAFencedBlockAfterTheInShortSectionLeavesTheSummaryOpeningThePage(): void
    {
        $page = new MarkdownPage('docs/page.md', ['# Title', '', '## In short', 'Summary.', '', '', '', ''], [5 => '```', 6 => 'example', 7 => '```']);

        self::assertEquals(new MarkdownSummary(1, true), $page->summary());
    }

    public function testAnIndentedCodeBlockBeforeTheInShortHeadingMeansTheSummaryDoesNotOpenThePage(): void
    {
        $summary = $this->page('# Title', '', '    code', '', '## In short', 'Summary.')->summary();

        self::assertEquals(new MarkdownSummary(1, false), $summary);
    }

    public function testAnEmptyInShortSectionCountsNoWords(): void
    {
        $summary = $this->page('# Title', '### In short', '', '### Next', 'Text after.')->summary();

        self::assertEquals(new MarkdownSummary(0, true), $summary);
    }

    public function testAnOversizedSummaryCountsEveryWordUpToTheNextHeadingOfItsLevel(): void
    {
        $summary = $this->page('# Title', '### In short', $this->words(130), '#### Detail', $this->words(10), '### Next', $this->words(5))->summary();

        self::assertEquals(new MarkdownSummary(140, true), $summary);
    }

    public function testAPageWithoutAnInShortSectionHasNoSummary(): void
    {
        self::assertNull($this->page('# Title', 'Prose.')->summary());
    }

    public function testAQuotedInShortHeadingIsNotThePagesSummary(): void
    {
        self::assertNull($this->page('# Title', '', '> ### In short', '> One two three.', '', '## Next', 'More.')->summary());
    }

    public function testAHeadingInsideAQuoteDoesNotEndTheInShortSection(): void
    {
        $summary = $this->page('## Title', '### In short', 'One two.', '', '> ### Aside', '> '.$this->words(130), '', '## Next', 'More.')->summary();

        self::assertEquals(new MarkdownSummary(132, true), $summary);
    }

    public function testAQuotedTitleDoesNotOpenThePage(): void
    {
        self::assertEquals(new MarkdownSummary(2, false), $this->page('> # Quote', '## In short', 'One two.')->summary());
    }

    public function testAnInShortHeadingInsideAListItemIsNotThePagesSummary(): void
    {
        self::assertNull($this->page('# Title', '', '- Item.', '', '  ## In short', '  One two.')->summary());
    }

    public function testAnInShortHeadingInsideAMultiLineCommentIsNotThePagesSummary(): void
    {
        self::assertNull($this->page('# Title', '<!--', '## In short', '-->', 'Prose.')->summary());
    }

    public function testAnInShortHeadingAfterACommentOnTheSameLineIsNoHeading(): void
    {
        self::assertNull($this->page('# Title', '<!-- note -->## In short', 'One two.')->summary());
    }

    public function testCommentsHoldNoSummaryWords(): void
    {
        $summary = $this->page('# Title', '## In short', '<!-- hidden words -->', '<!--', 'more hidden', '    indented hidden', '-->', 'Seen <!-- not --> text.', '- <!-- only a comment -->')->summary();

        self::assertEquals(new MarkdownSummary(2, true), $summary);
    }

    public function testTextInAQuoteInsideAListItemCountsAsSummaryWords(): void
    {
        self::assertEquals(new MarkdownSummary(2, true), $this->page('# Title', '## In short', '- > Real text.', '## Body')->summary());
    }

    public function testAHeadingInAQuoteInsideAListItemHoldsNoSummaryWords(): void
    {
        self::assertEquals(new MarkdownSummary(0, true), $this->page('# Title', '## In short', '- > ### Detail', '## Body')->summary());
    }

    public function testAHeadingInAQuoteOnAContinuationLineOfAWideItemHoldsNoSummaryWords(): void
    {
        self::assertEquals(new MarkdownSummary(0, true), $this->page('# T', '## In short', '-   ### A', '', '    > ### Detail', '## Body')->summary());
    }

    public function testTextInAQuoteOnAContinuationLineOfAWideItemCountsAsSummaryWords(): void
    {
        self::assertEquals(new MarkdownSummary(2, true), $this->page('# T', '## In short', '-   ### A', '', '    > Real text.', '## Body')->summary());
    }

    #[DataProvider('tabbedQuotedHeadings')]
    public function testAHeadingAfterATabAfterAQuoteMarkerInsideAListItemHoldsNoSummaryWords(string $line): void
    {
        self::assertEquals(new MarkdownSummary(0, true), $this->page('## In short', '', $line, '', '## Body')->summary());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tabbedQuotedHeadings(): array
    {
        return [
            'spaces after the quote marker' => ['-  >    ### Detail'],
            'a tab after the quote marker' => ["-  > \t### Detail"],
            'a tab before a nested item' => ["-  > \t- ### Detail"],
        ];
    }

    public function testTextAfterATabAfterAQuoteMarkerInsideAListItemCountsAsSummaryWords(): void
    {
        self::assertEquals(new MarkdownSummary(2, true), $this->page('## In short', '', "-  > \tReal text.", '', '## Body')->summary());
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('quotedCommentsInItems')]
    public function testACommentInAQuoteInsideAListItemHoldsNoSummaryWords(array $lines): void
    {
        self::assertEquals(new MarkdownSummary(0, true), $this->page('## In short', '', ...[...$lines, '', '## Body'])->summary());
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function quotedCommentsInItems(): array
    {
        return [
            'a blank quoted line in the comment' => [['- > <!--', '  >', '  > Hidden words', '  > -->']],
            'a wide item' => [['-   > <!--', '    > Hidden words', '    > -->']],
            'a wide item with a blank quoted line' => [['-   > <!--', '    >', '    > Hidden words', '    > -->']],
        ];
    }

    public function testALineWithoutTheQuoteMarkerEndsACommentInAQuoteInsideAListItem(): void
    {
        self::assertEquals(new MarkdownSummary(2, true), $this->page('## In short', '', '- > <!--', '', '  Shown words', '  -->', '', '## Body')->summary());
    }

    public function testAHeadingOnAContinuationLineOfAWideItemInAQuoteInsideAListItemHoldsNoSummaryWords(): void
    {
        self::assertEquals(new MarkdownSummary(0, true), $this->page('## In short', '', '-   > -   ### A', '', '    >     ### Detail', '', '## Body')->summary());
    }

    public function testTextOnAContinuationLineOfAWideItemInAQuoteInsideAListItemCountsAsSummaryWords(): void
    {
        self::assertEquals(new MarkdownSummary(2, true), $this->page('## In short', '', '-   > -   ### A', '', '    >     Real text.', '', '## Body')->summary());
    }

    public function testAParagraphInAQuoteInsideAListItemAfterAnItemOpenedOnTheQuoteLineIsMeasured(): void
    {
        $paragraphs = $this->page('- > -   ### Heading', '  >     '.$this->words(81))->paragraphs();

        self::assertContains(81, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $paragraphs));
    }

    public function testAnIndentedLineAfterAQuotedListItemLazilyContinuesItsParagraph(): void
    {
        $paragraphs = $this->page('> - Lead.', '    '.$this->words(81))->paragraphs();

        self::assertSame([82], array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $paragraphs));
    }

    public function testATabAfterAListMarkerInAQuoteIsMeasuredFromTheStartOfTheLine(): void
    {
        self::assertEquals(new MarkdownSummary(0, true), $this->page('## In short', '', "> -\t<!--", '>   Hidden words.', '>   -->', '', '## Body')->summary());
    }

    public function testATabAfterAQuoteMarkerKeepsTheItemContentColumnOfItsListItem(): void
    {
        self::assertEquals(new MarkdownSummary(0, true), $this->page('## In short', '', ">\t- <!--", '>     Hidden words.', '>     -->', '', '## Body')->summary());
    }

    public function testACommentInAQuoteInsideAListItemInAQuoteHoldsNoSummaryWords(): void
    {
        self::assertEquals(new MarkdownSummary(0, true), $this->page('## In short', '', '> - > <!--', '>   >', '>   > Hidden words', '>   > -->', '', '## Body')->summary());
    }

    public function testALineWithoutTheInnerQuoteMarkerEndsACommentInAQuoteInsideAListItemInAQuote(): void
    {
        self::assertEquals(new MarkdownSummary(2, true), $this->page('## In short', '', '> - > <!--', '>', '>   Shown words', '>   -->', '', '## Body')->summary());
    }

    public function testACommentOnItsOwnLineAboveTheInShortHeadingLeavesItOpeningThePage(): void
    {
        self::assertEquals(new MarkdownSummary(1, true), $this->page('# Title', '', '<!-- note -->', '', '## In short', 'Text.')->summary());
    }

    public function testTextAfterTheEndOfACommentAboveTheInShortHeadingMeansTheSummaryDoesNotOpenThePage(): void
    {
        self::assertEquals(new MarkdownSummary(1, false), $this->page('# Title', '<!--', 'note', '--> Shown.', '', '## In short', 'Text.')->summary());
    }

    public function testASummaryWithOnlyAHeadingAndACommentHoldsNoWords(): void
    {
        self::assertFalse($this->page('# Title', '## In short', '<!-- soon -->', '### Detail')->summary()?->fits(120));
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('commentsOpenedOnAClosingLine')]
    public function testACommentOpenedOnTheLineThatClosesAnotherHidesItsLinesToo(array $lines, int $visibleWords): void
    {
        $summary = $this->page('# Title', '## In short', '', ...[...$lines, '', '## Details'])->summary();

        self::assertSame($visibleWords, $summary?->words);
    }

    /**
     * @return array<string, array{list<string>, int}>
     */
    public static function commentsOpenedOnAClosingLine(): array
    {
        return [
            'two comments, text around' => [['Before <!--', 'first hidden line', '--> <!--', 'second hidden line', '--> after.'], 2],
            'only hidden text' => [['<!--', 'first', '--> <!--', 'hidden words only', '-->'], 0],
            'closed comment then opener after the end' => [['<!--', 'first', '--> seen <!-- c --> <!--', 'hidden words', '-->'], 1],
        ];
    }

    public function testASetextHeadingInTheSummaryAddsNoSummaryWords(): void
    {
        self::assertSame(0, $this->page('# In short', '', 'Details', '-------', '', '# Body')->summary()?->words);
    }

    public function testAParagraphBeforeABlankLineAndAThematicBreakStillCounts(): void
    {
        self::assertSame(2, $this->page('# In short', '', 'Seen words', '', '---', '', '# Body')->summary()?->words);
    }

    public function testASetextHeadingOfTheSummarysLevelEndsTheSection(): void
    {
        self::assertSame(1, $this->page('## In short', '', 'Summary.', '', 'Details', '-------', '', 'Body text after.')->summary()?->words);
    }

    public function testASummaryOfBackToBackCommentsOnlyDoesNotFit(): void
    {
        self::assertFalse($this->page('# Title', '## In short', '', '<!--', 'first', '--> <!--', 'hidden words only', '-->')->summary()?->fits(120));
    }

    public function testAnInlineCommentLeftOpenAcrossABlankLineHidesNoLaterParagraph(): void
    {
        $summary = $this->page('# Title', '', '## In short', '', 'See <!--', '', $this->words(200), '', '-->', '', '## Next', 'More.')->summary();

        self::assertEquals(new MarkdownSummary(201, true), $summary);
    }

    public function testAnInlineCommentLeftOpenAcrossABlankLineKeepsItsOwnParagraphVisible(): void
    {
        $summary = $this->page('# Title', '## In short', 'See <!-- this', 'and that', '', 'More.')->summary();

        self::assertEquals(new MarkdownSummary(5, true), $summary);
    }

    public function testAnInlineCommentClosedInsideItsParagraphHidesItsLines(): void
    {
        $summary = $this->page('# Title', '## In short', 'See <!--', 'hidden words', '--> this.', '', 'More.')->summary();

        self::assertEquals(new MarkdownSummary(3, true), $summary);
    }

    public function testACommentBlockStillHidesItsLinesAcrossABlankLine(): void
    {
        $summary = $this->page('# Title', '## In short', '<!--', 'hidden', '', 'still hidden', '-->', 'Seen.')->summary();

        self::assertEquals(new MarkdownSummary(1, true), $summary);
    }

    public function testAQuotedCommentOpenerDoesNotHideTheUnquotedTextBelowIt(): void
    {
        $summary = $this->page('# Title', '> <!--', 'Intro text a reader sees.', '-->', '', '## In short', '', 'Summary.')->summary();

        self::assertEquals(new MarkdownSummary(1, false), $summary);
    }

    public function testAQuotedCommentHidesItsQuotedLines(): void
    {
        $summary = $this->page('# Title', '> <!--', '> hidden', '> -->', '', '## In short', '', 'Summary.')->summary();

        self::assertEquals(new MarkdownSummary(1, true), $summary);
    }

    public function testAHeadingRightAfterAListMarkerHoldsNoSummaryWords(): void
    {
        $summary = $this->page('# Title', '## In short', '', '- ### Detail', '', '## Details')->summary();

        self::assertEquals(new MarkdownSummary(0, true), $summary);
    }

    public function testAHeadingAfterNestedListMarkersHoldsNoSummaryWords(): void
    {
        $summary = $this->page('# Title', '## In short', '', '- - ### Detail', '', '## Details')->summary();

        self::assertEquals(new MarkdownSummary(0, true), $summary);
    }

    public function testACommentOpenedOnAListMarkerEndsWithItsItemSoTheTextAfterItCountsAsSummaryWords(): void
    {
        $summary = $this->page('## In short', '', 'Brief.', '', '- <!--', '', $this->words(120), '', '## Details')->summary();

        self::assertEquals(new MarkdownSummary(121, true), $summary);
    }

    public function testACommentOpenedOnAListMarkerStaysOpenOverLinesIndentedToItsItem(): void
    {
        $summary = $this->page('## In short', '', 'Brief.', '', '- <!--', '', '  '.$this->words(120), '  -->', '', '## Details')->summary();

        self::assertEquals(new MarkdownSummary(1, true), $summary);
    }

    public function testAHeadingIndentedUnderABareListMarkerHoldsNoSummaryWords(): void
    {
        $summary = $this->page('# Title', '## In short', '', '-', '    ### Detail', '', '## Details')->summary();

        self::assertEquals(new MarkdownSummary(0, true), $summary);
    }

    public function testABareMarkerUnderAnItemsTextIsItsSetextUnderlineSoTheItemAddsNoSummaryWords(): void
    {
        $summary = $this->page('# Title', '## In short', '', '- a', '  -', '      ### Detail', '', '## Details')->summary();

        self::assertEquals(new MarkdownSummary(0, true), $summary);
    }

    /**
     * @param list<string> $summaryLines
     */
    #[DataProvider('setextHeadingsInAQuoteOrAnItem')]
    public function testASetextHeadingInsideAQuoteOrAListItemAddsNoSummaryWords(array $summaryLines): void
    {
        self::assertSame(0, $this->page('## In short', '', ...[...$summaryLines, '', '## Body'])->summary()?->words);
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function setextHeadingsInAQuoteOrAnItem(): array
    {
        return [
            'quoted' => [['> Details', '> -------']],
            'in an item, level 1' => [['- Details', '  =======']],
            'in an item, level 2' => [['- Details', '  -------']],
            'two quoted lines' => [['> More', '> Details', '> =======']],
            'two lines in an item' => [['- More', '  Details', '  =======']],
            'an item in a quote' => [['> - Details', '>   =======']],
            'a quote in an item' => [['- > Details', '  > =======']],
            'a lazy line in the heading' => [['- Details', 'lazy', '  =======']],
            'a dashed underline after an inline comment opener' => [['> Details <!--', '> ---', '> -->']],
            'an underline of equals signs after an inline comment opener' => [['Details <!--', '===', '-->']],
        ];
    }

    /**
     * @param list<string> $summaryLines
     */
    #[DataProvider('underlinesOutsideTheParagraphsQuoteOrItem')]
    public function testAnUnderlineOutsideTheQuoteOrItemOfItsParagraphLeavesTheSummaryWords(array $summaryLines, int $words): void
    {
        self::assertSame($words, $this->page('## In short', '', ...[...$summaryLines, '', '## Body'])->summary()?->words);
    }

    /**
     * @return array<string, array{list<string>, int}>
     */
    public static function underlinesOutsideTheParagraphsQuoteOrItem(): array
    {
        return [
            'a break after a quote' => [['> Details', '-------'], 1],
            'lazy equals signs after a quote' => [['> Details', '======='], 1],
            'a blank line before a break in an item' => [['- Details', '', '  ---'], 1],
            'a break at the margin after an item' => [['- Details', '---'], 1],
            'lazy equals signs at the margin after an item' => [['- Details', '==='], 1],
            'a blank quoted line before a quoted break' => [['> Details', '>', '> ---'], 1],
            'a break under a quoted heading' => [['> # Head', '> ---', '> text'], 1],
            'an underline in the item but outside its quote' => [['- > Details', '  ======='], 1],
            'text after a quoted setext heading' => [['> Details', '> ---', '> text here'], 2],
            'a paragraph above the heading in the item' => [['- Intro', '', '  Details', '  -------'], 1],
        ];
    }

    public function testASetextHeadingInsideAQuoteDoesNotEndTheSection(): void
    {
        self::assertSame(2, $this->page('## In short', '', '> Details', '> =======', '', 'Seen words', '', '## Body')->summary()?->words);
    }

    public function testAnInlineCommentDoesNotCrossAHeading(): void
    {
        $summary = $this->page('## In short', '', 'Brief <!--', '### Detail', $this->words(60), $this->words(60), '-->', '', '## Body')->summary();

        self::assertSame(121, $summary?->words);
    }

    /**
     * @param list<string> $summaryLines
     */
    #[DataProvider('headingLineOpeners')]
    public function testACommentLeftOpenOnAHeadingLineHidesNoLineBelowIt(array $summaryLines, int $words): void
    {
        self::assertSame($words, $this->page('## In short', '', ...[...$summaryLines, '', '## Body'])->summary()?->words);
    }

    /**
     * @return array<string, array{list<string>, int}>
     */
    public static function headingLineOpeners(): array
    {
        $words = trim(str_repeat('body ', 60));

        return [
            'a subheading' => [['### Detail <!--', $words, $words, '-->'], 120],
            'a heading without text' => [['### <!--', $words, $words, '-->'], 120],
            'a heading on a list marker' => [['- ### Detail <!--', '  '.$words, '  '.$words, '  -->'], 120],
            'a heading in a quote' => [['> ### Detail <!--', '> '.$words, '> '.$words, '> -->'], 120],
            'a heading in an item' => [['- a', '  ### Detail <!--', '  '.$words, '  -->'], 61],
            'closed on the heading line' => [['### Detail <!-- note -->', $words, $words], 120],
            'allow side: after paragraph text' => [['Seen <!--', $words, $words, '-->'], 1],
            'allow side: after a comment that starts the line' => [['<!-- note -->### Detail <!--', $words, '-->'], 1],
        ];
    }

    /**
     * @param list<string> $summaryLines
     */
    #[DataProvider('linesThatEndTheParagraphOfAnInlineComment')]
    public function testAnInlineCommentDoesNotCrossALineThatEndsItsParagraph(array $summaryLines, int $words): void
    {
        self::assertSame($words, $this->page('## In short', '', ...[...$summaryLines, '', '## Body'])->summary()?->words);
    }

    /**
     * @return array<string, array{list<string>, int}>
     */
    public static function linesThatEndTheParagraphOfAnInlineComment(): array
    {
        return [
            'a thematic break' => [['Brief <!--', '***', 'seen words', '-->'], 3],
            'a list item' => [['Brief <!--', '- seen words', '-->'], 3],
            'a quote' => [['Brief <!--', '> seen words', '-->'], 3],
            'a heading in the item' => [['- Brief <!--', '  ### Detail', '  seen words', '  -->'], 3],
        ];
    }

    public function testAListInsideAQuoteEndsWithTheQuoteSoAnIndentedHeadingBelowEndsTheSummary(): void
    {
        $summary = $this->page('## In short', '', '> - One.', '', '  ## Details', '', 'Body.')->summary();

        self::assertEquals(new MarkdownSummary(1, true), $summary);
    }

    public function testAListInsideAQuoteEndsWithTheQuoteSoALaterQuoteIsAParagraphOfItsOwn(): void
    {
        $page = $this->page('> - Item.', '', '>   '.$this->words(40), '>     ### '.$this->words(41));

        self::assertSame([1, 81], array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testAQuoteAfterAnOuterListReadsNoneOfTheOuterItems(): void
    {
        $page = $this->page('- Item.', '', '>   '.$this->words(40), '>     ### '.$this->words(41));

        self::assertSame([1, 81], array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    public function testAListInsideAQuoteInsideAnItemLeavesTheOuterItemOpenAfterTheQuote(): void
    {
        $summary = $this->page('## In short', '', '- A', '  > - B', '  ## Details', '', '  '.$this->words(121), '', '## Body')->summary();

        self::assertEquals(new MarkdownSummary(123, true), $summary);
    }

    public function testATopLevelQuoteAfterAListEndsTheListSoTheIndentedHeadingAfterItIsThePagesOwn(): void
    {
        $summary = $this->page('## In short', '', '- Summary.', '', '> Aside.', '', '  ## Details', '', $this->words(121))->summary();

        self::assertEquals(new MarkdownSummary(2, true), $summary);
    }

    public function testAListMarkerInsideACommentOpensNoItemForTheHeadingBelowIt(): void
    {
        $summary = $this->page('<!--', '- hidden', '-->', '  ## In short', '', 'Summary.')->summary();

        self::assertEquals(new MarkdownSummary(1, true), $summary);
    }

    public function testHashesIndentedFourSpacesOutsideAListStillContinueTheParagraph(): void
    {
        $summary = $this->page('# Title', '## In short', '', 'One two', '    ### three', '', '## Details')->summary();

        self::assertEquals(new MarkdownSummary(3, true), $summary);
    }

    public function testAListItemOfProseStillHoldsItsSummaryWords(): void
    {
        $summary = $this->page('# Title', '## In short', '', '- One two.', '', '## Details')->summary();

        self::assertEquals(new MarkdownSummary(2, true), $summary);
    }

    public function testProseThatStartsWithAPipeIsAParagraph(): void
    {
        $paragraphs = $this->page('| is the pipe operator in PHP', '', 'After.')->paragraphs();

        self::assertSame(['| is the pipe operator in PHP', 'After.'], $this->texts($paragraphs));
    }

    public function testATableWithoutOuterPipesIsNotProse(): void
    {
        $paragraphs = $this->page('Name | Value', '--- | ---', 'a | b', 'no pipe row', '', 'After.')->paragraphs();

        self::assertSame(['After.'], $this->texts($paragraphs));
    }

    public function testIndentedCodeIsNotCounted(): void
    {
        $page = $this->page('Intro.', '', '    code here', '', '    more code', '', 'After.');

        self::assertSame(['Intro.', 'After.'], $this->texts($page->paragraphs()));
        self::assertSame(2, $page->words());
    }

    public function testAnIndentedLineRightAfterProseContinuesTheParagraph(): void
    {
        self::assertSame(['Intro more'], $this->texts($this->page('Intro', '    more')->paragraphs()));
    }

    public function testAnIndentedLineInsideAListIsTheItemsContent(): void
    {
        $paragraphs = $this->page('- An item.', '', '    Its second paragraph.')->paragraphs();

        self::assertSame(['An item.', 'Its second paragraph.'], $this->texts($paragraphs));
    }

    public function testProseDirectlyAfterALoneFramedLineStillCounts(): void
    {
        $paragraphs = $this->page('## Section', '| Symfony Lock | used | T1 #1 | `src/` |', 'Prose right after it.')->paragraphs();

        self::assertSame(['Prose right after it.'], $this->texts($paragraphs));
    }

    public function testSeveralFramedLinesWithoutADelimiterRowAreTableRows(): void
    {
        $paragraphs = $this->page('| first row |', '| second row |', '', 'After.')->paragraphs();

        self::assertSame(['After.'], $this->texts($paragraphs));
    }

    public function testAQuotedLineDirectlyAfterATableEndsTheTableSoTheQuoteIsMeasured(): void
    {
        $paragraphs = $this->page('| a | b |', '|---|---|', '| c | d |', '> '.$this->words(81))->paragraphs();

        self::assertSame([81], array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $paragraphs));
    }

    public function testATableEndsAtAHeading(): void
    {
        $paragraphs = $this->page('| a | b |', '|---|---|', '## Next', 'Prose.')->paragraphs();

        self::assertSame(['Prose.'], $this->texts($paragraphs));
    }

    public function testATableEndsAtAListItem(): void
    {
        $paragraphs = $this->page('| a | b |', '|---|---|', '- an item', 'continued')->paragraphs();

        self::assertSame(['an item continued'], $this->texts($paragraphs));
    }

    public function testAnUnquotedLineRightAfterAQuotedParagraphContinuesIt(): void
    {
        $paragraphs = $this->page('> Quoted start', 'lazy end', '', 'After.')->paragraphs();

        self::assertSame(['Quoted start lazy end', 'After.'], $this->texts($paragraphs));
    }

    public function testAThematicBreakIsNoListItemAndNoWord(): void
    {
        $page = $this->page('Before.', '', '* * *', '', 'After.');

        self::assertSame(['Before.', 'After.'], $this->texts($page->paragraphs()));
        self::assertSame(2, $page->words());
    }

    public function testADelimiterRowWithFewerColumnsThanTheHeaderStartsNoTable(): void
    {
        $page = $this->page('First | Second', '| --- |', 'This prose should be measured.');

        self::assertSame(['First | Second', 'This prose should be measured.'], $this->texts($page->paragraphs()));
    }

    public function testADelimiterCellWithoutAHyphenStartsNoTable(): void
    {
        $page = $this->page('First | Second', '--- | :', 'This prose should be measured.');

        self::assertSame(['First | Second --- | : This prose should be measured.'], $this->texts($page->paragraphs()));
    }

    public function testAValidDelimiterRowStillStartsATable(): void
    {
        $page = $this->page('First | Second', ':--- | ---:', 'Row | cell', '', 'Prose.');

        self::assertSame(['Prose.'], $this->texts($page->paragraphs()));
    }

    public function testHashesRightAfterTheHeadingTextAreNoClosingSequence(): void
    {
        $summary = $this->page('# Title', '## In short###', 'Tiny.', '## In short', $this->words(130))->summary();

        self::assertEquals(new MarkdownSummary(130, false), $summary);
    }

    public function testAClosingSequenceAfterASpaceStillMarksTheSummary(): void
    {
        $summary = $this->page('# Title', '## In short ##', 'One two.')->summary();

        self::assertEquals(new MarkdownSummary(2, true), $summary);
    }

    public function testAQuotedSummaryHeadingAfterATabIsNotThePagesSummary(): void
    {
        self::assertNull($this->page('# Title', ">\t## In short", '> One two.', '## Next')->summary());
    }

    public function testIndentedCodeInsideAListItemIsNotCounted(): void
    {
        $page = $this->page('- Item.', '', '      code words');

        self::assertSame(['Item.'], $this->texts($page->paragraphs()));
        self::assertSame(1, $page->words());
    }

    public function testAParagraphIndentedToTheListItemsContentIsProse(): void
    {
        $page = $this->page('- Item.', '', '  More of the item.');

        self::assertSame(['Item.', 'More of the item.'], $this->texts($page->paragraphs()));
    }

    public function testADelimiterRowIndentedFourSpacesContinuesTheParagraph(): void
    {
        $page = $this->page('Name | Value', '    --- | ---', 'This prose should be measured.');

        self::assertSame(['Name | Value --- | --- This prose should be measured.'], $this->texts($page->paragraphs()));
    }

    public function testADelimiterRowIndentedThreeSpacesStillStartsATable(): void
    {
        $page = $this->page('Name | Value', '   --- | ---', 'Row | cell', '', 'Prose.');

        self::assertSame(['Prose.'], $this->texts($page->paragraphs()));
    }

    public function testAListItemWhoseFirstLineIsIndentedCodeIsNotCounted(): void
    {
        $page = $this->page('-     code words', '', 'After.');

        self::assertSame(['After.'], $this->texts($page->paragraphs()));
        self::assertSame(1, $page->words());
    }

    public function testAListItemWithAShortGapIsProse(): void
    {
        $page = $this->page('-    item words', '', 'After.');

        self::assertSame(['item words', 'After.'], $this->texts($page->paragraphs()));
    }

    public function testAHeadingInsideAListItemKeepsTheItemOpenForTheProseAfterIt(): void
    {
        $page = $this->page('- Item.', '', '  ## Heading', '', '    Item prose.');

        self::assertSame(['Item.', 'Item prose.'], $this->texts($page->paragraphs()));
    }

    public function testAHeadingAtTheMarginEndsTheListSoIndentedLinesAfterItAreCode(): void
    {
        $page = $this->page('- Item.', '', '## Heading', '', '    code words');

        self::assertSame(['Item.'], $this->texts($page->paragraphs()));
    }

    public function testAHeadingIndentedPastAnItemsContentLeavesTheParagraphLimitAsBefore(): void
    {
        $page = $this->page('- '.$this->words(40), '    ### Detail', '    '.$this->words(41));

        self::assertContains(82, array_map(static fn (MarkdownParagraph $paragraph): int => $paragraph->words, $page->paragraphs()));
    }

    private function page(string ...$lines): MarkdownPage
    {
        return new MarkdownPage('docs/page.md', array_values($lines));
    }

    private function words(int $count): string
    {
        return trim(str_repeat('word ', $count));
    }

    /**
     * @param list<MarkdownParagraph> $paragraphs
     *
     * @return list<string>
     */
    private function texts(array $paragraphs): array
    {
        return array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->text, $paragraphs);
    }
}
