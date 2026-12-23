<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MarkedRegions::class)]
#[UsesClass(PageRegion::class)]
#[UsesClass(JourneyInputFailed::class)]
final class MarkedRegionsTest extends TestCase
{
    private const string PAGE = "Intro\n\n<!-- journey:begin glance -->\nold\n<!-- journey:end glance -->\n\nStory.\n\n<!-- journey:begin chart -->\nkeep\n<!-- journey:end chart -->\nEnd\n";

    public function testOnlyTheLinesBetweenTheMarkersChange(): void
    {
        $page = new MarkedRegions()->replaced(self::PAGE, [new PageRegion('glance', 'new')]);

        self::assertSame(str_replace("\nold\n", "\n\nnew\n", self::PAGE), $page);
    }

    // Because kramdown, which builds the published site, takes a table directly under a comment for a paragraph.
    public function testATableStandsAfterAnEmptyLineAndARerunAddsNoSecondOne(): void
    {
        $regions = [new PageRegion('glance', "| A | B |\n|---|---|\n| 1 | 2 |")];

        $page = new MarkedRegions()->replaced(self::PAGE, $regions);

        self::assertStringContainsString("<!-- journey:begin glance -->\n\n| A | B |\n", $page);
        self::assertSame($page, new MarkedRegions()->replaced($page, $regions));
    }

    public function testAPageWithoutTheMarkersOfARegionIsRefused(): void
    {
        $this->expectException(JourneyInputFailed::class);
        $this->expectExceptionMessageMatches('/'.preg_quote('exactly one begin and one end marker for milestones', '/').'/');

        new MarkedRegions()->replaced(self::PAGE, [new PageRegion('milestones', 'x')]);
    }

    public function testADuplicatedMarkerIsRefused(): void
    {
        $this->expectException(JourneyInputFailed::class);

        new MarkedRegions()->replaced(self::PAGE.self::PAGE, [new PageRegion('glance', 'x')]);
    }

    public function testAnEndMarkerBeforeItsBeginMarkerIsRefused(): void
    {
        $this->expectException(JourneyInputFailed::class);
        $this->expectExceptionMessageMatches('/'.preg_quote('comes before', '/').'/');

        new MarkedRegions()->replaced("<!-- journey:end glance -->\n<!-- journey:begin glance -->\n", [new PageRegion('glance', 'x')]);
    }
}
