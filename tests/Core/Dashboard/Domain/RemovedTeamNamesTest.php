<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

#[CoversNothing]
final class RemovedTeamNamesTest extends TestCase
{
    use RemovedTeamNames;

    public function testAFormerlyInTheBodyTextDoesNotHideAJudgeInTheTitleAttribute(): void
    {
        $page = new Crawler('<span title="Builder (available)">(formerly judge</span>');

        $this->expectException(AssertionFailedError::class);

        self::assertPageNamesNoRemovedTeamName($page);
    }

    #[TestWith(['<p>Build<strong>er</strong></p>'])]
    #[TestWith(['<p><em>J</em>udge</p>'])]
    #[TestWith(['<p>the judge<span>s</span> decide</p>'])]
    public function testARemovedNameSplitByInlineMarkupInsideOneWordFails(string $html): void
    {
        $this->expectException(AssertionFailedError::class);

        self::assertPageNamesNoRemovedTeamName(new Crawler($html));
    }

    public function testARemovedNameGluedToANeighbouringElementFails(): void
    {
        $page = new Crawler('<dl><dt>judge</dt><dd>1</dd></dl>');

        $this->expectException(AssertionFailedError::class);

        self::assertPageNamesNoRemovedTeamName($page);
    }

    public function testAFormerlyOpenedInOneParagraphDoesNotHideAJudgeInTheNext(): void
    {
        $page = new Crawler('<html><body><p>Developer (formerly builder</p><p>the judge)</p></body></html>');

        $this->expectException(AssertionFailedError::class);

        self::assertPageNamesNoRemovedTeamName($page);
    }

    public function testThePageIsLeftAsItWasRead(): void
    {
        $page = new Crawler('<p>Developer (formerly <em>builder</em>)</p>');

        self::assertPageNamesNoRemovedTeamName($page);

        self::assertSame('Developer (formerly builder)', $page->filter('p')->text());
    }

    public function testARemovedNameInsideFormerlyInATooltipPasses(): void
    {
        $page = new Crawler('<div><span title="Developer (formerly builder)">Developer</span></div>');

        self::assertPageNamesNoRemovedTeamName($page);
        $this->addToAssertionCount(1);
    }

    public function testAFormerlyPhraseWithInlineMarkupInTheBodyTextPasses(): void
    {
        $page = new Crawler('<p>Developer (formerly <em>builder</em>)</p>');

        self::assertPageNamesNoRemovedTeamName($page);
        $this->addToAssertionCount(1);
    }

    public function testARemovedNameInThePageTitleFails(): void
    {
        $page = new Crawler('<html><head><title>The judge</title></head><body><p>Developer</p></body></html>');

        $this->expectException(AssertionFailedError::class);

        self::assertPageNamesNoRemovedTeamName($page);
    }

    public function testAFormerlyInOneTooltipDoesNotHideARemovedNameInItsNeighbour(): void
    {
        $page = new Crawler('<div><span title="Developer (formerly builder)">a</span><span title="judge">b</span></div>');

        $this->expectException(AssertionFailedError::class);

        self::assertPageNamesNoRemovedTeamName($page);
    }

    public function testARemovedNameInBodyTextFailsWhenOnlyAnAttributeSaysFormerly(): void
    {
        $page = new Crawler('<div><span title="(formerly judge)">the judge</span></div>');

        $this->expectException(AssertionFailedError::class);

        self::assertPageNamesNoRemovedTeamName($page);
    }

    #[TestWith(['<p>Developer (formerly builder) <span title="the judge decides">x</span></p>'])]
    #[TestWith(['<li>Maintainer (formerly maintainer agent) <a aria-label="Builder slot" href="#">1</a></li>'])]
    #[TestWith(['<p>Developer (formerly <span title="Builder">builder</span>)</p>'])]
    #[TestWith(['<p>Developer (formerly builder)<span aria-label="Judge">Ready</span></p>'])]
    public function testAFormerlyInTheTextDoesNotHideARemovedNameInADescendantsAttribute(string $html): void
    {
        $this->expectException(AssertionFailedError::class);

        self::assertPageNamesNoRemovedTeamName(new Crawler($html));
    }

    #[TestWith(['<div>(formerly assistant<hr> judge)</div>'])]
    #[TestWith(['<div>Developer (formerly builder<div></div> the judge)</div>'])]
    #[TestWith(['<td>Developer (formerly builder<ul></ul>the judge)</td>'])]
    #[TestWith(['<div>(formerly assistant<p>x</p> judge)</div>'])]
    #[TestWith(['<div>judge<hr>1</div>'])]
    public function testAFormerlyDoesNotReachAcrossABlockWithOrWithoutText(string $html): void
    {
        $this->expectException(AssertionFailedError::class);

        self::assertPageNamesNoRemovedTeamName(new Crawler($html));
    }

    #[TestWith(['<p>Build<span>e</span><strong>r</strong></p>'])]
    #[TestWith(['<p><span>judge</span><span>1</span></p>'])]
    public function testARemovedNameAcrossOrNextToInlineMarkupFails(string $html): void
    {
        $this->expectException(AssertionFailedError::class);

        self::assertPageNamesNoRemovedTeamName(new Crawler($html));
    }

    #[TestWith(['<p>Build</p><p>er</p>'])]
    #[TestWith(['<p>Developer (<em>formerly</em> builder)</p>'])]
    #[TestWith(['<p>Developer (FORMERLY builder)</p>'])]
    #[TestWith(['<p>Developer (formerly <em>builder</em>)</p>'])]
    #[TestWith(['<p>Developer (formerly <em>builder</em>) and <strong>Maintainer</strong></p>'])]
    public function testTextAPageShowsWithoutARemovedNamePasses(string $html): void
    {
        self::assertPageNamesNoRemovedTeamName(new Crawler($html));
        $this->addToAssertionCount(1);
    }
}
