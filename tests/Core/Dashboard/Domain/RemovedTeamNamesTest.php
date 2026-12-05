<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

#[CoversNothing]
final class RemovedTeamNamesTest extends TestCase
{
    use RemovedTeamNames;

    public function testAFormerlyInTheBodyTextDoesNotHideAJudgeInTheTitleAttribute(): void
    {
        $page = new Crawler('<div><span title="Builder (available)">(formerly judge</span>)</div>');

        $this->expectException(AssertionFailedError::class);

        self::assertPageNamesNoRemovedTeamName($page);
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
}
