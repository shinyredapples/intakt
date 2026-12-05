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

    // Each text node and each attribute value is its own string, so a "(formerly ...)" in one never hides a name in another.
    private static function assertPageNamesNoRemovedTeamName(Crawler $page): void
    {
        $document = $page->getNode(0)?->ownerDocument;
        self::assertNotNull($document);

        foreach ((new DOMXPath($document))->query('//text()[not(parent::script) and not(parent::style)] | //@*') ?: [] as $node) {
            self::assertNamesNoRemovedTeamName($node->nodeValue ?? '');
        }
    }
}
