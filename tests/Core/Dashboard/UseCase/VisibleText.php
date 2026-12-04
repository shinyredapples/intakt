<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Symfony\Component\DomCrawler\Crawler;

// Only what a reader sees or hears, because ids, classes and data hooks keep the old names on purpose (#4304, #4018).
trait VisibleText
{
    // Each part has its whitespace folded to single spaces, so a line break marks a part boundary nothing on the page can forge, and the "(formerly" exception stops at it.
    private static function visibleTextOf(Crawler $page): string
    {
        return implode("\n", self::visibleTextsOf($page));
    }

    // The page text first, then each label and tooltip on its own, so a test can check every part apart and a "(formerly" in one part cannot cover a name in the next.
    /** @return list<string> */
    private static function visibleTextsOf(Crawler $page): array
    {
        // CSS can show two spans as separate lines, and inline markup can sit inside a phrase, so every node boundary counts as one space.
        $texts = [implode(' ', self::valuesOf($page, '//body//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::template)]'))];

        // Labels and tooltips are read apart from the text, because one read in place would split the phrase around its element, and two neighbours would form a phrase nobody sees.
        foreach (self::valuesOf($page, '//body//@aria-label | //body//@title | //body//@alt | //body//@placeholder') as $value) {
            $texts[] = $value;
        }

        return array_map(static fn (string $text): string => (string) preg_replace('/\s+/u', ' ', $text), $texts);
    }

    /** @return list<string> */
    private static function valuesOf(Crawler $page, string $xpath): array
    {
        return $page->filterXPath($xpath)->each(static fn (Crawler $node): string => (string) $node->getNode(0)?->nodeValue);
    }
}
