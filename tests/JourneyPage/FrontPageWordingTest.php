<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

// Issue #4754, D5 and D7: the site promotes neither the hackathon nor a framework; the upstream fixes stay as one plain sentence.
#[CoversNothing]
final class FrontPageWordingTest extends TestCase
{
    private const string PAGES = __DIR__.'/../../docs/pages';

    public function testNoPageOfTheSiteNamesTheHackathonOrSymfony(): void
    {
        foreach (['index.html', 'team.html'] as $page) {
            $html = (string) file_get_contents(self::PAGES.'/'.$page);

            self::assertStringNotContainsStringIgnoringCase('hackathon', $html, $page);
            self::assertStringNotContainsStringIgnoringCase('symfony', $html, $page);
        }
    }

    public function testTheHomePageKeepsTheUpstreamFixesAsOneLinkedSentence(): void
    {
        $html = (string) file_get_contents(self::PAGES.'/index.html');

        self::assertSame(1, substr_count($html, 'href="https://github.com/shinyredapples/intakt#found-and-fixed-upstream"'));
        self::assertStringNotContainsString('href="highlights/"', $html);
    }
}
