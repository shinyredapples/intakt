<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Tests\Core\Dashboard\Domain\RemovedTeamNames;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

#[CoversNothing]
final class VisibleTextTest extends TestCase
{
    use RemovedTeamNames;
    use VisibleText;

    public function testAPhraseStaysTogetherAcrossInlineMarkup(): void
    {
        $page = new Crawler('<html><body><p>Handed over to the <strong>maintainer</strong> agent.</p></body></html>');

        self::assertStringContainsString('Handed over to the maintainer agent.', self::visibleTextOf($page));
    }

    public function testAPhraseDirectlyInTheBodyStaysTogetherAcrossInlineMarkup(): void
    {
        $page = new Crawler('<html><body>Handed over to the <strong>maintainer</strong> agent.</body></html>');

        self::assertMatchesRegularExpression('/\bmaintainer agent\b/i', self::visibleTextOf($page));
    }

    public function testTwoSpansWithoutSpaceBetweenThemStayApart(): void
    {
        $page = new Crawler('<html><body><a><span>round 1</span><span>alpha, judged</span><span>Round id</span></a></body></html>');

        self::assertMatchesRegularExpression('/\bjudged\b/', self::visibleTextOf($page));
    }

    public function testTextOfTwoBlocksStaysApart(): void
    {
        $page = new Crawler('<html><body><ul><li>Judge</li><li>Next</li></ul></body></html>');

        self::assertMatchesRegularExpression('/\bJudge\s+Next\b/', self::visibleTextOf($page));
    }

    public function testTheTextOfAScriptIsNotRead(): void
    {
        $page = new Crawler('<html><body><p>Board</p><script>const judge = 1;</script></body></html>');

        self::assertStringNotContainsString('judge', self::visibleTextOf($page));
    }

    public function testALabelTitleAltOrPlaceholderIsRead(): void
    {
        $page = new Crawler('<html><body><span aria-label="a" title="b"></span><img alt="c"><input placeholder="d"></body></html>');

        self::assertSame("a\nb\nc\nd", trim(self::visibleTextOf($page)));
    }

    public function testAPhraseAroundAnInlineTooltipStaysTogether(): void
    {
        $page = new Crawler('<html><body><p>Ask the maintainer <span title="Project upkeep">agent</span>.</p></body></html>');

        self::assertMatchesRegularExpression('/\bmaintainer agent\b/i', self::visibleTextOf($page));
    }

    public function testAPhraseDirectlyInTheBodyStaysTogetherAroundAnInlineTooltip(): void
    {
        $page = new Crawler('<html><body>Ask the maintainer <span title="Project upkeep">agent</span>.</body></html>');

        self::assertMatchesRegularExpression('/\bmaintainer agent\b/i', self::visibleTextOf($page));
    }

    public function testAPhraseAroundAnInlineLabelStaysTogether(): void
    {
        $page = new Crawler('<html><body><p>The review <button aria-label="What is a panel?">panel</button> found it.</p></body></html>');

        self::assertMatchesRegularExpression('/\breview panel\b/i', self::visibleTextOf($page));
    }

    public function testTheTooltipOfAnInlineElementIsStillRead(): void
    {
        $page = new Crawler('<html><body><p>Ask the maintainer <span title="Project upkeep">agent</span>.</p></body></html>');

        self::assertStringContainsString('Project upkeep', self::visibleTextOf($page));
    }

    public function testTwoNeighbouringTooltipsDoNotFormAPhrase(): void
    {
        $page = new Crawler('<html><body><span title="maintainer"></span><span title="agent"></span></body></html>');

        self::assertDoesNotMatchRegularExpression('/\bmaintainer agent\b/i', self::visibleTextOf($page));
    }

    public function testATooltipDoesNotFormAPhraseWithTheTextBeforeIt(): void
    {
        $page = new Crawler('<html><body><p>Ask the maintainer</p><span title="agent"></span></body></html>');

        self::assertDoesNotMatchRegularExpression('/\bmaintainer agent\b/i', self::visibleTextOf($page));
    }

    public function testAFormerlyInThePageTextDoesNotCoverARemovedNameInATooltip(): void
    {
        $page = new Crawler('<html><body><span title="Builder (available)">(formerly judge</span></body></html>');

        $this->expectException(AssertionFailedError::class);

        self::assertNoPartNamesARemovedTeamName(self::visibleTextsOf($page));
    }

    public function testAFormerlyInThePageTextDoesNotCoverARemovedNameInATooltipOfTheJoinedText(): void
    {
        $page = new Crawler('<body><span title="Builder (available)">(formerly judge</span></body>');

        $this->expectException(AssertionFailedError::class);

        self::assertNamesNoRemovedTeamName(self::visibleTextOf($page));
    }

    public function testARemovedNameInsideFormerlyOfTheJoinedTextPasses(): void
    {
        $page = new Crawler('<html><body><span title="Checked">Checked (formerly judged)</span></body></html>');

        self::assertNamesNoRemovedTeamName(self::visibleTextOf($page));
    }

    public function testAFormerlyNameInThePageTextAndAPlainTooltipPass(): void
    {
        $page = new Crawler('<html><body><span title="Checked">Checked (formerly judged)</span></body></html>');

        self::assertNoPartNamesARemovedTeamName(self::visibleTextsOf($page));
        self::assertSame(['Checked (formerly judged)', 'Checked'], self::visibleTextsOf($page));
    }
}
