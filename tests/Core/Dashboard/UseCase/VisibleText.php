<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Symfony\Component\DomCrawler\Crawler;

// Only what a reader sees or hears, because ids, classes and data hooks keep the old names on purpose (#4304, #4018).
trait VisibleText
{
    private static function visibleTextOf(Crawler $page): string
    {
        $parts = $page->filterXPath('//body//text()[not(ancestor::script) and not(ancestor::style)] | //body//@aria-label | //body//@title | //body//@alt | //body//@placeholder')
            ->each(static fn (Crawler $node): string => (string) $node->getNode(0)?->nodeValue);

        return implode("\n", $parts);
    }
}
