<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Symfony\Component\DomCrawler\Crawler;

// Only what a reader sees or hears, because ids, classes and data hooks keep the old names on purpose (#4304, #4018).
trait VisibleText
{
    private static function visibleTextOf(Crawler $page): string
    {
        // CSS can show two spans as separate lines, and inline markup can sit inside a phrase, so every node boundary counts as one space.
        $text = implode(' ', self::valuesOf($page, '//body//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::template)]'));

        // A label or tooltip is read on its own, never as part of the sentence around its element: it follows the text, behind a separator no phrase can cross.
        foreach (self::valuesOf($page, '//body//@aria-label | //body//@title | //body//@alt | //body//@placeholder') as $value) {
            $text .= ' | '.$value;
        }

        return (string) preg_replace('/\s+/u', ' ', $text);
    }

    /** @return list<string> */
    private static function valuesOf(Crawler $page, string $xpath): array
    {
        return array_values($page->filterXPath($xpath)->each(static fn (Crawler $node): string => (string) $node->getNode(0)?->nodeValue));
    }
}
