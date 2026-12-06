<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingKind;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\FollowUpNote;
use Intakt\Core\Review\Contract\SameCause;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\QuotesInChange;
use Intakt\Core\Review\Domain\ReviewersAgree;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewersAgree::class)]
#[UsesClass(QuotesInChange::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(Finding::class)]
#[UsesClass(SameCause::class)]
final class ReviewersAgreeTest extends TestCase
{
    private const string CHANGE = "+    public function total(): int\n+    {\n+        return \$this->sum;\n";
    private const string LITERALS = "+    return total(\"A B\") . total(\"A  B\");\n";

    public function testReviewersWhoAllApproveAgree(): void
    {
        self::assertTrue($this->agree([$this->approval(), $this->approval()]));
    }

    public function testReviewersOfARoundWithoutVerdictsDoNotAgree(): void
    {
        self::assertFalse($this->agree([]));
    }

    public function testAnApprovalAndAChangesVerdictDoNotAgree(): void
    {
        self::assertFalse($this->agree([$this->approval(), $this->changes($this->finding('The `total` loses the discount.'))]));
    }

    public function testReviewersWhoBlockWithTheSameFindingAgree(): void
    {
        $text = 'The `total` loses the discount.';

        self::assertTrue($this->agree([$this->changes($this->finding($text)), $this->changes($this->finding($text))]));
    }

    public function testReviewersWhoShareEveryP2FindingAgree(): void
    {
        $first = 'The `total` loses the discount.';
        $second = 'The `sum` is never reset.';

        self::assertTrue($this->agree([
            $this->changes($this->finding($first, Severity::P2), $this->finding($second, Severity::P2)),
            $this->changes($this->finding($second, Severity::P2), $this->finding($first, Severity::P2)),
        ]));
    }

    public function testReviewersWithABlockingFindingNotAllOfThemRaiseDoNotAgree(): void
    {
        $shared = 'The `total` loses the discount.';

        self::assertFalse($this->agree([
            $this->changes($this->finding($shared), $this->finding('The `sum` is never reset.')),
            $this->changes($this->finding($shared)),
        ]));
    }

    public function testReviewersWhoRaiseTheSameTextAtDifferentSeveritiesDoNotAgree(): void
    {
        $text = 'The `total` loses the discount.';

        self::assertFalse($this->agree([$this->changes($this->finding($text)), $this->changes($this->finding($text, Severity::P2))]));
    }

    public function testAP3FindingOfAnyReviewerIsNotAgreement(): void
    {
        $text = 'The `total` loses the discount.';

        self::assertFalse($this->agree([
            $this->changes($this->finding($text), $this->finding('The `sum` could read better.', Severity::P3)),
            $this->changes($this->finding($text)),
        ]));
    }

    public function testASharedP3FindingIsNotAgreement(): void
    {
        $text = 'The `sum` could read better.';

        self::assertFalse($this->agree([$this->changes($this->finding($text, Severity::P3)), $this->changes($this->finding($text, Severity::P3))]));
    }

    public function testAnApprovalCarryingAP3FindingIsNotAgreement(): void
    {
        $approval = new Verdict(Decision::Approve, [$this->finding('The `sum` could read better.', Severity::P3)], [], []);

        self::assertFalse($this->agree([$approval, $this->approval()]));
    }

    public function testAnApprovalWithAFollowUpIsNotAgreement(): void
    {
        $approval = new Verdict(Decision::Approve, [], [], [new FollowUpNote('Rename `sum` in a later change.')]);

        self::assertFalse($this->agree([$approval, $this->approval()]));
    }

    public function testAFailedReviewIsNotAgreement(): void
    {
        self::assertFalse($this->agree([Verdict::noTools(), Verdict::noTools()]));
    }

    public function testASharedFindingWhoseQuotesAreNotInTheChangeIsNotAgreement(): void
    {
        $text = 'The `discountRate` is applied twice.';

        self::assertFalse($this->agree([$this->changes($this->finding($text)), $this->changes($this->finding($text))]));
    }

    public function testASharedFindingWithoutAQuoteToCheckPassesTheQuoteCheck(): void
    {
        $text = 'The cart loses its discount.';

        self::assertTrue($this->agree([$this->changes($this->finding($text)), $this->changes($this->finding($text))]));
    }

    public function testFindingsThatDifferOnlyInLetterCaseAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding('The `total` loses the discount.')),
            $this->changes($this->finding('the `total` loses the discount.')),
        ]));
    }

    public function testFindingsThatDifferOnlyInLetterCaseInsideACodeSpanAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding('The `total` loses the discount.')),
            $this->changes($this->finding('The `Total` loses the discount.')),
        ]));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding('The literal `"A B"` in `total` is wrong.')),
            $this->changes($this->finding('The literal `"A  B"` in `total` is wrong.')),
        ]));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceOfTheProseAroundACodeSpanAreShared(): void
    {
        self::assertTrue($this->agree([
            $this->changes($this->finding('The literal `"A B"` is wrong in total.')),
            $this->changes($this->finding("  The   literal\n`\"A B\"`  is\twrong in total. ")),
        ], self::LITERALS));
    }

    // Between the first and the last backtick only a full Markdown parser could tell spans from prose, so that stretch is compared exactly; the cost is one model call.
    public function testFindingsThatDifferOnlyInProseWhiteSpaceBetweenTwoCodeSpansAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding('The literal `"A B"` in `total` is wrong.')),
            $this->changes($this->finding('The literal `"A B"`  in `total` is wrong.')),
        ], self::LITERALS));
    }

    public function testTheSameFindingAtDifferentFilesIsNotShared(): void
    {
        $text = 'The cart loses its discount.';

        self::assertFalse($this->agree([
            $this->changes($this->finding($text)),
            $this->changes($this->finding($text, file: 'src/Order.php')),
        ]));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanAfterAnEscapedBacktickAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding('A \` marker and `"A B"` in `total` are wrong.')),
            $this->changes($this->finding('A \` marker and `"A  B"` in `total` are wrong.')),
        ], self::LITERALS));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanAfterAnEscapedBackslashAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding('A \\\\`"A B"` in total is wrong.')),
            $this->changes($this->finding('A \\\\`"A  B"` in total is wrong.')),
        ], self::LITERALS));
    }

    public function testFindingsWithALoneBacktickAfterAnEscapedBackslashAndAnEscapedBacktickDoNotAgree(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding('A \\\\\\`"A B"` in total is wrong.')),
            $this->changes($this->finding('A \\\\\\`"A  B"` in total is wrong.')),
        ], self::LITERALS));
    }

    public function testFindingsWithABacktickRunWithoutACloserDoNotAgreeEvenWhenTheyDifferOnlyInProseWhiteSpace(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding('The ``` fence and the ` mark are wrong.')),
            $this->changes($this->finding('The ``` fence  and the `  mark are wrong.')),
        ], "+    // A fence and \"A B\" here\n"));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanAfterABacktickRunWithoutACloserAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding('The ``` fence and `"A B"` are wrong.')),
            $this->changes($this->finding('The ``` fence and `"A  B"` are wrong.')),
        ], self::LITERALS));
    }

    public function testFindingsThatDifferOnlyInANonbreakingSpaceOfTheProseAreShared(): void
    {
        self::assertTrue($this->agree([
            $this->changes($this->finding("The\u{00A0}cart loses its discount.")),
            $this->changes($this->finding('The cart loses its discount.')),
        ]));
    }

    public function testFindingsWithALoneBacktickBeforeAListItemHoldingACodeSpanDoNotAgree(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("A lone ` marker.\n- The literal `\"A B\"` is wrong.")),
            $this->changes($this->finding("A lone ` marker.\n- The literal `\"A  B\"` is wrong.")),
        ], self::LITERALS));
    }

    public function testFindingsWithACodeSpanBrokenByABlankLineDoNotAgree(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding('The literal `"A B"` is wrong.')),
            $this->changes($this->finding("The literal `\"A\n\nB\"` is wrong.")),
        ], self::LITERALS));
    }

    public function testTheSameFindingWithALoneBacktickAgreesWithItself(): void
    {
        $text = 'The ` mark loses the discount.';

        self::assertTrue($this->agree([$this->changes($this->finding($text)), $this->changes($this->finding($text))]));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanBetweenLoneBackticksOnListItemsAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("A lone ` marker.\n- The literal `\"A B\"` is wrong.\n- Another lone ` marker.")),
            $this->changes($this->finding("A lone ` marker.\n- The literal `\"A  B\"` is wrong.\n- Another lone ` marker.")),
        ], self::LITERALS));
    }

    public function testFindingsWithLoneBackticksOnListItemsDoNotAgreeWhenTheyDifferOnlyInProseWhiteSpace(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("A lone ` marker.\n- The literal `\"A B\"` is wrong.\n- Another lone ` marker.")),
            $this->changes($this->finding("A lone ` marker.\n- The  literal `\"A B\"` is wrong.\n- Another lone ` marker.")),
        ], self::LITERALS));
    }

    public function testTheSameFindingWithLoneBackticksOnListItemsAgreesWithItself(): void
    {
        $text = "A lone ` marker.\n- The literal `\"A B\"` is wrong.\n- Another lone ` marker.";

        self::assertTrue($this->agree([$this->changes($this->finding($text)), $this->changes($this->finding($text))], self::LITERALS));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blockBoundaries(): iterable
    {
        yield 'bullet list item' => ["\n- "];
        yield 'bullet list item with a star' => ["\n* "];
        yield 'bullet list item with a plus' => ["\n+ "];
        yield 'ordered list item' => ["\n1. "];
        yield 'ordered list item with a parenthesis' => ["\n12) "];
        yield 'indented list item' => ["\n   - "];
        yield 'heading' => ["\n# "];
        yield 'block quote' => ["\n> "];
        yield 'backtick fence' => ["\n```\n"];
        yield 'tilde fence' => ["\n~~~\n"];
        yield 'thematic break with stars' => ["\n***\n"];
        yield 'thematic break with underscores' => ["\n___\n"];
        yield 'setext underline with dashes' => ["\n---\n"];
        yield 'setext underline with equals' => ["\n===\n"];
        yield 'blank line' => ["\n\n"];
        yield 'blank line with a CRLF' => ["\r\n\r\n"];
    }

    // Whatever block a Markdown reader starts there, the span between the lone backticks keeps its white space, so different literals are never shared.
    #[DataProvider('blockBoundaries')]
    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanBetweenLoneBackticksInOtherBlocksAreNotShared(string $boundary): void
    {
        $text = static fn (string $literal): string => "A lone ` marker.{$boundary}The literal `{$literal}` is wrong.{$boundary}Another lone ` marker.";

        self::assertFalse($this->agree([
            $this->changes($this->finding($text('"A B"'))),
            $this->changes($this->finding($text('"A  B"'))),
        ], self::LITERALS));
    }

    public function testFindingsThatShareACodeSpanBeforeAHashThatStartsNoHeadingAreShared(): void
    {
        self::assertTrue($this->agree([
            $this->changes($this->finding("The `total\n#discount` call loses the discount.")),
            $this->changes($this->finding("The `total\n#discount` call  loses the discount.")),
        ], '+ total #discount'));
    }

    public function testFindingsThatShareACodeSpanHoldingALineBreakBeforeALineThatStartsNoBlockAreShared(): void
    {
        self::assertTrue($this->agree([
            $this->changes($this->finding("The `total\n-discount` call loses the discount.")),
            $this->changes($this->finding("The `total\n-discount` call  loses the discount.")),
        ], "+    // total -discount\n"));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanHoldingALineBreakBeforeALineThatStartsNoBlockAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("The `total\n-discount` call loses the discount.")),
            $this->changes($this->finding("The `total\n -discount` call loses the discount.")),
        ], "+    // total -discount\n"));
    }

    public function testFindingsThatAreNotValidUtf8AndDifferAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("The cart\xFF loses its discount.")),
            $this->changes($this->finding("The cart\xFE loses its discount.")),
        ]));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanAfterALoneBacktickInTheParagraphBeforeAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("A lone ` marker.\n\nThe literal `\"A B\"` is wrong.")),
            $this->changes($this->finding("A lone ` marker.\n\nThe literal `\"A  B\"` is wrong.")),
        ], self::LITERALS));
    }

    public function testFindingsWithALoneBacktickInTheParagraphBeforeDoNotAgreeEvenWhenTheyDifferOnlyInProseWhiteSpace(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("A lone ` marker.\n\nThe literal `\"A B\"` is wrong.")),
            $this->changes($this->finding("A lone `  marker. \r\n \t\n\nThe  literal `\"A B\"` is wrong.")),
        ], self::LITERALS));
    }

    public function testFindingsThatDifferOnlyInANulByteBeforeABlankLineAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("The cart loses its discount.\0\n\nThe total is wrong.")),
            $this->changes($this->finding("The cart loses its discount.\n\nThe total is wrong.")),
        ]));
    }

    public function testFindingsThatDifferOnlyInANulByteAtTheEndAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("The cart loses its discount.\0")),
            $this->changes($this->finding('The cart loses its discount.')),
        ]));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceAroundABlankLineAreShared(): void
    {
        self::assertTrue($this->agree([
            $this->changes($this->finding("The cart loses its discount.\n\nThe total is wrong.")),
            $this->changes($this->finding("  The cart loses its discount. \t\n \n  The total\tis    wrong. \n")),
        ]));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanHoldingOneLineBreakAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("The literal `total(\n\"A B\")` is wrong.")),
            $this->changes($this->finding("The literal `total(\n\"A  B\")` is wrong.")),
        ], self::LITERALS));
    }

    public function testFindingsThatShareACodeSpanHoldingOneLineBreakAreShared(): void
    {
        self::assertTrue($this->agree([
            $this->changes($this->finding("The literal `total(\n\"A B\")` is wrong.")),
            $this->changes($this->finding("The  literal `total(\n\"A B\")` is wrong.")),
        ], self::LITERALS));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanHoldingOneCrlfLineBreakAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("The literal `z\r\n\"A B\"` is wrong.")),
            $this->changes($this->finding("The literal `z\r\n\"A  B\"` is wrong.")),
        ], self::LITERALS));
    }

    public function testFindingsThatShareACodeSpanHoldingOneCrlfLineBreakAreShared(): void
    {
        self::assertTrue($this->agree([
            $this->changes($this->finding("The literal `z\r\n\"A B\"` is wrong.")),
            $this->changes($this->finding("The  literal `z\r\n\"A B\"` is wrong.")),
        ], self::LITERALS));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanHoldingOneCarriageReturnAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("The literal `z\r\"A B\"` is wrong.")),
            $this->changes($this->finding("The literal `z\r\"A  B\"` is wrong.")),
        ], self::LITERALS));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanAfterALoneBacktickAndACrlfBlankLineAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("A lone ` marker.\r\n\r\nThe literal `\"A B\"` is wrong.")),
            $this->changes($this->finding("A lone ` marker.\r\n\r\nThe literal `\"A  B\"` is wrong.")),
        ], self::LITERALS));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanWhoseLineEndsInACyrillicLetterAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("The literal `z\u{0445}\n\"A B\"` is wrong.")),
            $this->changes($this->finding("The literal `z\u{0445}\n\"A  B\"` is wrong.")),
        ], self::LITERALS));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeSpanWhoseLineEndsInALatinLetterWithARingAreNotShared(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("The literal `z\u{00C5}\n\"A B\"` is wrong.")),
            $this->changes($this->finding("The literal `z\u{00C5}\n\"A  B\"` is wrong.")),
        ], self::LITERALS));
    }

    public function testFindingsThatShareACodeSpanWhoseLineEndsInACyrillicLetterAreShared(): void
    {
        self::assertTrue($this->agree([
            $this->changes($this->finding("The literal `z\u{0445}\n\"A B\"` is wrong.")),
            $this->changes($this->finding("The  literal `z\u{0445}\n\"A B\"` is wrong.")),
        ], self::LITERALS));
    }

    public function testReviewersWhoAskForChangesWithoutAFindingDoNotAgree(): void
    {
        self::assertFalse($this->agree([$this->changes(), $this->changes()]));
    }

    public function testAnApprovalAndAChangesVerdictWithTheSameFindingDoNotAgree(): void
    {
        $finding = $this->finding('The cart loses its discount.');

        self::assertFalse($this->agree([new Verdict(Decision::Approve, [$finding], [], []), $this->changes($finding)]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function codeLineStarts(): iterable
    {
        yield 'tilde fence' => ["\n~~~php\n"];
        yield 'tilde fence after three spaces' => ["\n   ~~~~\n"];
        yield 'tilde fence after a carriage return' => ["\r~~~\r"];
        yield 'tilde fence in a list item' => ["\n- ~~~\n  "];
        yield 'tilde fence in a block quote' => ["\n> ~~~\n> "];
        yield 'unclosed backtick fence' => ["\n\n```php\n"];
        yield 'unclosed backtick fence in a block quote' => ["\n\n> ```php\n> "];
        yield 'line indented by four spaces' => ["\n\n    "];
        yield 'line indented by a tab' => ["\n\n\t"];
        yield 'line indented by two spaces and a tab' => ["\n\n  \t"];
        yield 'indented code in a list item' => ["\n-     "];
        yield 'indented code in an ordered list item' => ["\n12)     "];
        yield 'indented code in a block quote' => ["\n>     "];
    }

    #[DataProvider('codeLineStarts')]
    public function testFindingsThatDifferOnlyInWhiteSpaceInsideACodeBlockAreNotShared(string $start): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding("The call is wrong.{$start}total(\"A B\");")),
            $this->changes($this->finding("The call is wrong.{$start}total(\"A  B\");")),
        ], self::LITERALS));
    }

    #[DataProvider('codeLineStarts')]
    public function testTheSameFindingWithACodeBlockAgreesWithItself(string $start): void
    {
        $text = "The call is wrong.{$start}total(\"A B\");";

        self::assertTrue($this->agree([$this->changes($this->finding($text)), $this->changes($this->finding($text))], self::LITERALS));
    }

    public function testAFindingThatStartsWithAnIndentedCodeLineIsComparedExactly(): void
    {
        self::assertFalse($this->agree([
            $this->changes($this->finding('    total("A B");')),
            $this->changes($this->finding('    total("A  B");')),
        ], self::LITERALS));
    }

    public function testAReviewerWhoNamesTheSameFindingTwiceAgreesWithOneWhoNamesItOnce(): void
    {
        $finding = $this->finding('The `total` loses the discount.');

        self::assertTrue($this->agree([$this->changes($finding, $finding), $this->changes($finding)]));
    }

    public function testReviewersWhoBlockThemselvesWithTheSameFindingAgree(): void
    {
        $blocked = new Verdict(Decision::Blocked, [$this->finding('The `total` loses the discount.')], [], []);

        self::assertTrue($this->agree([$blocked, $blocked]));
    }

    public function testFindingsThatDifferOnlyInWhiteSpaceInsideAFencedBlockHoldingABlankLineAreNotShared(): void
    {
        $text = static fn (string $literal): string => "The call is wrong:\n\n```php\ntotal();\n\n{$literal}\n```\n";

        self::assertFalse($this->agree([
            $this->changes($this->finding($text('"A B"'))),
            $this->changes($this->finding($text('"A  B"'))),
        ], "+ total();\n\n\"A B\"\n\"A  B\"\n"));
    }

    public function testTheOnlyVerdictOfARoundAgreesWithItself(): void
    {
        self::assertTrue($this->agree([$this->changes($this->finding('The cart loses its discount.'))]));
    }

    public function testABlockingFindingEveryReviewerRaisedIsSharedBesideAP3(): void
    {
        $shared = $this->finding('The total skips the discount.');
        $small = $this->finding('Name the total.', Severity::P3);

        self::assertSame([$shared], new ReviewersAgree()->sharedBlocking([$this->changes($shared, $small), $this->changes($shared)], [$shared, $small]));
    }

    public function testABlockingFindingOnlyOneReviewerRaisedIsNotShared(): void
    {
        $shared = $this->finding('The total skips the discount.');
        $alone = $this->finding('The rounding is wrong.', Severity::P2);

        self::assertSame([$shared], new ReviewersAgree()->sharedBlocking([$this->changes($shared, $alone), $this->changes($shared)], [$shared, $alone]));
    }

    public function testAP3EveryReviewerRaisedIsNotSharedBlocking(): void
    {
        $small = $this->finding('Name the total.', Severity::P3);

        self::assertSame([], new ReviewersAgree()->sharedBlocking([$this->changes($small), $this->changes($small)], [$small]));
    }

    public function testNoFindingIsSharedWhenTheReviewersDecideDifferently(): void
    {
        $shared = $this->finding('The total skips the discount.');

        self::assertSame([], new ReviewersAgree()->sharedBlocking([$this->changes($shared), new Verdict(Decision::Approve, [$shared], [], [])], [$shared]));
    }

    public function testNoFindingIsSharedWhenAReviewerWithholdsApprovalWithoutAFinding(): void
    {
        $shared = $this->finding('The total skips the discount.');

        self::assertSame([], new ReviewersAgree()->sharedBlocking([$this->changes($shared), $this->changes()], [$shared]));
    }

    public function testNoFindingIsSharedWithoutVerdicts(): void
    {
        self::assertSame([], new ReviewersAgree()->sharedBlocking([], [$this->finding('The total skips the discount.')]));
    }

    public function testALaterFindingWithTheWordsOfEarlierOnesIsLinkedToTheNearest(): void
    {
        $findings = [$this->findingAt('F1', 3, 'The total skips the discount.'), $this->findingAt('F2', 5, 'The rounding is wrong.'), $this->findingAt('F3', 5, "The total  skips\nthe discount."), $this->findingAt('F4', 7, 'The total skips the discount.')];

        self::assertSame(['F3' => 'F1', 'F4' => 'F3'], iterator_to_array(new ReviewersAgree()->sameCauses($findings)));
    }

    public function testADistantFirstCitationDoesNotKeepANearbyPairApart(): void
    {
        $text = 'The total skips the discount.';

        self::assertSame(['F2' => 'F1', 'F3' => 'F2'], iterator_to_array(new ReviewersAgree()->sameCauses([$this->findingAt('F1', 1, $text), $this->findingAt('F2', 7, $text), $this->findingAt('F3', 9, $text)])));
    }

    public function testEquallyNearEarlierCitationsLinkToTheOneFirstInPanelOrder(): void
    {
        $text = 'The total skips the discount.';

        self::assertSame(['F2' => 'F1', 'F3' => 'F1'], iterator_to_array(new ReviewersAgree()->sameCauses([$this->findingAt('F1', 7, $text), $this->findingAt('F2', 3, $text), $this->findingAt('F3', 5, $text)])));
    }

    public function testFindingsThatDifferInSeverityOrFileAreNotLinked(): void
    {
        $text = 'The total skips the discount.';
        $lessUrgent = new Finding('F2', Severity::P2, 'src/Cart.php', 3, null, $text, FixableBy::Developer, false, null, null);
        $elsewhere = new Finding('F3', Severity::P1, 'src/Order.php', 3, null, $text, FixableBy::Developer, false, null, null);

        self::assertSame([], iterator_to_array(new ReviewersAgree()->sameCauses([$this->findingAt('F1', 3, $text), $lessUrgent, $elsewhere])));
    }

    public function testAFindingStoredTwiceUnderOneIdIsNotLinkedToItself(): void
    {
        $finding = $this->findingAt('F1', 3, 'The total skips the discount.');

        self::assertSame([], iterator_to_array(new ReviewersAgree()->sameCauses([$finding, $finding])));
    }

    private function findingAt(string $id, int $line, string $text): Finding
    {
        return new Finding($id, Severity::P1, 'src/Cart.php', $line, null, $text, FixableBy::Developer, false, null, null);
    }

    private function approval(): Verdict
    {
        return new Verdict(Decision::Approve, [], [], []);
    }

    /**
     * @param list<Verdict> $verdicts
     */
    private function agree(array $verdicts, string $change = self::CHANGE): bool
    {
        return new ReviewersAgree()->agree($verdicts, $change);
    }

    private function finding(string $text, Severity $severity = Severity::P1, string $file = 'src/Cart.php'): Finding
    {
        return new Finding(
            id: 'a1',
            severity: $severity,
            file: $file,
            line: 12,
            symbol: null,
            text: $text,
            fixable_by: FixableBy::Developer,
            repeat: false,
            requirement: null,
            evidence: null,
            title: 'The cart loses its discount',
            kind: FindingKind::Other,
        );
    }

    private function changes(Finding ...$findings): Verdict
    {
        return new Verdict(Decision::Changes, array_values($findings), [], []);
    }
}
