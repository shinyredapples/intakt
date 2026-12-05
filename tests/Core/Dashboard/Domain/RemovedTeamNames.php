<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Symfony\Component\DomCrawler\Crawler;

// One home for the names the team renamed (#4032, docs/guide/glossary.md), so every dashboard text test refuses the same ones; a text may still name one inside "(formerly ...)".
trait RemovedTeamNames
{
    private const string FORMERLY = '/\(formerly [^)]*\)/i';

    private static function assertNamesNoRemovedTeamName(string $text): void
    {
        self::assertHoldsNoRemovedTeamName((string) preg_replace(self::FORMERLY, '', $text), $text);
    }

    // The page title and each attribute value a user sees are strings of their own, so a "(formerly ...)" in one never hides a name in another or in the body text.
    private static function assertPageNamesNoRemovedTeamName(Crawler $page): void
    {
        // A copy, because the "(formerly ...)" phrases are cut out of the tree below and the caller goes on reading its page.
        $document = $page->getNode(0)?->ownerDocument?->cloneNode(true);
        self::assertInstanceOf(DOMDocument::class, $document);
        $xpath = new DOMXPath($document);

        // A "(formerly ...)" counts only when the element whose own text opens it also closes it, inline markup inside it included, so one left open in a paragraph never hides a name in the next.
        $opening = $xpath->query('//body//*[text()[contains(translate(., "F", "f"), "(formerly ")]]');
        self::assertNotFalse($opening);
        foreach ($opening as $element) {
            self::assertInstanceOf(DOMElement::class, $element);
            $element->textContent = (string) preg_replace(self::FORMERLY, '', $element->textContent);
        }

        $body = $xpath->query('//body//text()[not(ancestor::script) and not(ancestor::style)]');
        self::assertNotFalse($body);
        $bodyText = [];
        foreach ($body as $node) {
            $bodyText[] = $node->nodeValue ?? '';
        }
        // Checked twice, because either joining alone hides a name: with a space between the text nodes a name glued to a neighbouring element (<dt>judge</dt><dd>1</dd>) keeps its word boundary, and with nothing between them a name split by inline markup inside one word (Build<strong>er</strong>) reads as the page displays it.
        self::assertHoldsNoRemovedTeamName(implode(' ', $bodyText));
        self::assertHoldsNoRemovedTeamName(implode('', $bodyText));

        $apart = $xpath->query("//head/title | //@*[name()='title' or name()='aria-label' or name()='alt' or name()='placeholder' or name()='aria-description']");
        self::assertNotFalse($apart);
        foreach ($apart as $node) {
            self::assertNamesNoRemovedTeamName($node->nodeValue ?? '');
        }
    }

    private static function assertHoldsNoRemovedTeamName(string $text, ?string $shown = null): void
    {
        self::assertDoesNotMatchRegularExpression('/\b(judges?|judged|judging|builders?|planners?|attackers?|gatekeepers?|sizers?|triage|panel|maintainer agent)\b/i', $text, $shown ?? $text);
    }
}
