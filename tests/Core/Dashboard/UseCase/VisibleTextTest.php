<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

#[CoversNothing]
final class VisibleTextTest extends TestCase
{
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

        self::assertSame('a b c d', trim(self::visibleTextOf($page)));
    }
}
