<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use DOMElement;
use DOMNode;
use DOMXPath;
use Symfony\Component\DomCrawler\Crawler;

// One home for the names the team renamed (#4032, docs/guide/glossary.md), so every dashboard text test refuses the same ones; a text may still name one inside "(formerly ...)".
trait RemovedTeamNames
{
    private const string FORMERLY = '/\(formerly [^)]*\)/i';

    // A browser starts a new line for these and runs the text of any other element on with its neighbours, so names are read across inline markup only.
    private const array BLOCKS = ['address', 'article', 'aside', 'blockquote', 'body', 'button', 'caption', 'dd', 'details', 'dialog', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'html', 'legend', 'li', 'main', 'nav', 'ol', 'option', 'p', 'pre', 'section', 'select', 'summary', 'table', 'tbody', 'td', 'template', 'tfoot', 'th', 'thead', 'tr', 'ul'];

    private static function assertNamesNoRemovedTeamName(string $text): void
    {
        self::assertHoldsNoRemovedTeamName((string) preg_replace(self::FORMERLY, '', $text), $text);
    }

    // The page title, each attribute value a user sees and each run of body text between two block boundaries are strings of their own, so a "(formerly ...)" in one never hides a name in another. The page is only read, never changed.
    private static function assertPageNamesNoRemovedTeamName(Crawler $page): void
    {
        $document = $page->getNode(0)?->ownerDocument;
        self::assertNotNull($document);
        $xpath = new DOMXPath($document);

        $body = $xpath->query('//body//node()[self::* or (self::text() and not(ancestor::script) and not(ancestor::style))]');
        self::assertNotFalse($body);
        // Text nodes inside one block join with nothing between them, so a name split by inline markup (Build<strong>er</strong>) reads as displayed, and a block boundary starts a new run, so a "(formerly ...)" left open in one block never reaches the next.
        $runs = [];
        $current = null;
        $boundary = true;
        foreach ($body as $node) {
            self::assertInstanceOf(DOMNode::class, $node);
            if ($node instanceof DOMElement) {
                // A block ends the run where it opens, also one that holds no text (a rule, an empty list): no text node has it as its block, so comparing blocks alone would read across it.
                $boundary = $boundary || self::isBlock($node);

                continue;
            }
            $block = self::blockOf($node);
            if ($boundary || $current !== $block) {
                $runs[] = ['text' => '', 'nodes' => []];
                $current = $block;
                $boundary = false;
            }
            $last = array_key_last($runs);
            $runs[$last]['nodes'][] = [strlen($runs[$last]['text']), strlen($node->nodeValue ?? '')];
            $runs[$last]['text'] .= $node->nodeValue ?? '';
        }
        foreach ($runs as $run) {
            $shown = $run['text'];
            // Each "(formerly ...)" is blanked where it stands, inline markup inside it included, so the run and its text nodes keep their offsets.
            $blanked = (string) preg_replace_callback(self::FORMERLY, static fn (array $match): string => str_repeat(' ', strlen($match[0])), $shown);
            self::assertHoldsNoRemovedTeamName($blanked, $shown);
            // Each text node is checked on its own as well, so a name next to the text of an inline neighbour (<span>judge</span><span>1</span>) keeps its word boundary.
            foreach ($run['nodes'] as [$start, $length]) {
                self::assertHoldsNoRemovedTeamName(substr($blanked, $start, $length), $shown);
            }
        }

        $apart = $xpath->query("//head/title | //@*[name()='title' or name()='aria-label' or name()='alt' or name()='placeholder' or name()='aria-description']");
        self::assertNotFalse($apart);
        foreach ($apart as $node) {
            self::assertNamesNoRemovedTeamName($node->nodeValue ?? '');
        }
    }

    private static function blockOf(DOMNode $node): ?DOMNode
    {
        for ($parent = $node->parentNode; $parent instanceof DOMNode; $parent = $parent->parentNode) {
            if (self::isBlock($parent)) {
                return $parent;
            }
        }

        return null;
    }

    private static function isBlock(DOMNode $node): bool
    {
        return in_array(strtolower($node->nodeName), self::BLOCKS, true);
    }

    private static function assertHoldsNoRemovedTeamName(string $text, ?string $shown = null): void
    {
        self::assertDoesNotMatchRegularExpression('/\b(judges?|judged|judging|builders?|planners?|attackers?|gatekeepers?|sizers?|triage|panel|maintainer agent)\b/i', $text, $shown ?? $text);
    }
}
