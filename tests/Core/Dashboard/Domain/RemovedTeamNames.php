<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use DOMXPath;
use Symfony\Component\DomCrawler\Crawler;

// One home for the names the team renamed (#4032, docs/guide/glossary.md), so every dashboard text test refuses the same ones; a text may still name one inside "(formerly ...)".
trait RemovedTeamNames
{
    private static function assertNamesNoRemovedTeamName(string $text): void
    {
        $withoutFormerly = (string) preg_replace('/\(formerly [^)]*\)/i', '', $text);

        self::assertDoesNotMatchRegularExpression('/\b(judges?|judged|judging|builders?|planners?|attackers?|gatekeepers?|sizers?|triage|panel|maintainer agent)\b/i', $withoutFormerly, $text);
    }

    // The body text is one string, so a "(formerly ...)" wrapped in inline markup still reads as one phrase; the page title and each attribute value a user sees are strings of their own, so a "(formerly ...)" in one never hides a name in another.
    private static function assertPageNamesNoRemovedTeamName(Crawler $page): void
    {
        $document = $page->getNode(0)?->ownerDocument;
        self::assertNotNull($document);
        $xpath = new DOMXPath($document);

        $body = $xpath->query('//body//text()[not(ancestor::script) and not(ancestor::style)]');
        self::assertNotFalse($body);
        $bodyText = [];
        foreach ($body as $node) {
            $bodyText[] = $node->nodeValue ?? '';
        }
        // Joined with a space, because text nodes of neighbouring elements would otherwise glue words and hide a name behind a word boundary.
        self::assertNamesNoRemovedTeamName(implode(' ', $bodyText));

        $apart = $xpath->query("//head/title | //@*[name()='title' or name()='aria-label' or name()='alt' or name()='placeholder' or name()='aria-description']");
        self::assertNotFalse($apart);
        foreach ($apart as $node) {
            self::assertNamesNoRemovedTeamName($node->nodeValue ?? '');
        }
    }
}
