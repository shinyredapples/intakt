<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Symfony\Component\DomCrawler\Crawler;

// What a reader sees or hears of a page: its text outside scripts and styles, and the labels and tooltips a screen reader or a hover gives, never ids, classes or data hooks (#4304).
trait VisibleText
{
    private static function visibleTextOf(Crawler $page): string
    {
        $parts = $page->filterXPath('//body//text()[not(ancestor::script) and not(ancestor::style)] | //body//@aria-label | //body//@title | //body//@alt | //body//@placeholder')
            ->each(static fn (Crawler $node): string => (string) $node->getNode(0)?->nodeValue);

        return implode("\n", $parts);
    }
}
