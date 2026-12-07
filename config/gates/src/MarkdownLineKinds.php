<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownLineKinds
{
    public const string HEADING = '/^ {0,3}(#{1,6})(?:[ \t]|$)/';

    public const string THEMATIC_BREAK = '/^ {0,3}([-*_])(?:[ \t]*\1){2,}[ \t]*$/';

    public const string LIST_ITEM = '/^[ \t]*(?:[-*+]|\d{1,9}[.)])(?:[ \t]+|$)/';

    public const string INDENTED_CODE = '/^(?: {4}| {0,3}\t)/';

    // Because CommonMark lets an HTML block interrupt a paragraph, a comment opener is no lazy continuation of the item before it.
    private const string COMMENT_START = '/^ {0,3}<!--/';

    /**
     * @param list<int>          $quoteIndents
     * @param array<int, int>    $fenceIndents
     * @param array<int, string> $fencedItems
     */
    public function __construct(
        private MarkdownListIndents $indents,
        private array $quoteIndents,
        private array $fenceIndents = [],
        private array $fencedItems = [],
        private MarkdownHeadingReading $headings = MarkdownHeadingReading::ItemContent,
    ) {
    }

    /**
     * @param list<int>        $depths
     * @param list<string>     $contents
     * @param array<int, true> $tableRows
     *
     * @return list<MarkdownLineKind>
     */
    public function of(array $depths, array $contents, array $tableRows): array
    {
        return $this->read($depths, $contents, $tableRows)[0];
    }

    /**
     * @param list<int>        $depths
     * @param list<string>     $contents
     * @param array<int, true> $tableRows
     *
     * @return array<int, true>
     */
    public function headingsInItems(array $depths, array $contents, array $tableRows): array
    {
        [$kinds, $openItems] = $this->read($depths, $contents, $tableRows);

        // A heading that keeps an item open is indented to its content, so it belongs to the item, not to the page.
        $inItems = array_filter($kinds, static fn (MarkdownLineKind $kind, int $index): bool => MarkdownLineKind::Heading === $kind && [] !== $openItems[$index], ARRAY_FILTER_USE_BOTH);

        return array_fill_keys(array_keys($inItems), true);
    }

    /**
     * @param list<int>        $depths
     * @param list<string>     $contents
     * @param array<int, true> $tableRows
     *
     * @return list<int>
     */
    public function itemColumns(array $depths, array $contents, array $tableRows): array
    {
        return array_map($this->indents->innermost(...), $this->read($depths, $contents, $tableRows)[1]);
    }

    /**
     * @param list<int>        $depths
     * @param list<string>     $contents
     * @param array<int, true> $tableRows
     *
     * @return array{list<MarkdownLineKind>, list<list<int>>}
     */
    private function read(array $depths, array $contents, array $tableRows): array
    {
        $kinds = [];
        $openItems = [];
        $listsByDepth = [];

        foreach ($contents as $index => $content) {
            $depth = $depths[$index];
            $listsByDepth = $this->outsideQuote($listsByDepth, $depth, $index);
            $previous = $this->previousKind($kinds, $depths, $index);
            $open = $this->indents->within($listsByDepth[$depth] ?? [], $this->fenceIndents[$index] ?? PHP_INT_MAX);
            // The blanking keeps only the marker of an item that opens with a fence, so the original line gives the item's content column.
            $content = $this->fencedItems[$index] ?? $content;
            $kind = isset($tableRows[$index]) ? MarkdownLineKind::Table : $this->kindOf($content, $previous, $open);
            $listsByDepth = $this->continuesAParagraph($kind, $previous, $this->withinItem($content, $open)) ? $listsByDepth : $this->listsAfter($listsByDepth, $depth, $this->openLists($kind, $content, $open));
            $listsByDepth = $this->withInlineQuote($listsByDepth, $content, $depth);
            $kinds[] = MarkdownLineKind::CodeItem === $kind ? MarkdownLineKind::Code : $kind;
            $openItems[] = $listsByDepth[$depth] ?? $open;
        }

        return [$kinds, $openItems];
    }

    // Because a quote indented less than an item's content is no part of that item, it ends that item and the lists inside it.
    /**
     * @param array<int, list<int>> $listsByDepth
     *
     * @return array<int, list<int>>
     */
    private function outsideQuote(array $listsByDepth, int $depth, int $index): array
    {
        if (0 < $depth) {
            $listsByDepth[0] = $this->indents->within($listsByDepth[0] ?? [], $this->quoteIndents[$index]);
        }

        return $listsByDepth;
    }

    /**
     * @param list<MarkdownLineKind> $kinds
     * @param list<int>              $depths
     */
    private function previousKind(array $kinds, array $depths, int $index): MarkdownLineKind
    {
        $before = $index - 1;

        if (!isset($kinds[$before], $depths[$before], $depths[$index])) {
            return MarkdownLineKind::Blank;
        }

        // Because CommonMark lets a line right after quoted prose or a quoted item's text lazily continue it, only other changes of quote depth start fresh.
        $continues = $depths[$before] === $depths[$index] || ($depths[$index] < $depths[$before] && $kinds[$before]->isText());

        return $continues ? $kinds[$before] : MarkdownLineKind::Blank;
    }

    /**
     * @param list<int> $lists
     */
    private function kindOf(string $content, MarkdownLineKind $previous, array $lists): MarkdownLineKind
    {
        return match (true) {
            '' === trim($content) => MarkdownLineKind::Blank,
            $this->startsIndentedCode($content, $previous, $lists) => MarkdownLineKind::Code,
            1 === preg_match(self::HEADING, MarkdownHeadingReading::ItemContent === $this->headings ? $this->withinItem($content, $lists) : $content) => MarkdownLineKind::Heading,
            1 === preg_match(self::THEMATIC_BREAK, $content) => MarkdownLineKind::Break,
            $this->indents->startsItem($content, $previous, $lists) => $this->indents->opensWithCode($content) ? MarkdownLineKind::CodeItem : MarkdownLineKind::ListItem,
            default => MarkdownLineKind::Prose,
        };
    }

    /**
     * @param list<int> $lists
     */
    private function startsIndentedCode(string $content, MarkdownLineKind $previous, array $lists): bool
    {
        // CommonMark: indented code cannot interrupt a paragraph, and inside a list item it starts four columns past the content of the item the line stays in.
        return $this->indents->indent($content) >= $this->indents->innermost($this->indents->within($lists, $this->indents->indent($content))) + 4
            && !$previous->isText();
    }

    /**
     * @param list<int> $lists
     */
    private function withinItem(string $content, array $lists): string
    {
        // Because CommonMark reads an item's lines from its content column, "-" and then "    ### Detail" holds a heading in the item.
        return $this->indents->outdented($content, $this->indents->innermost($this->indents->within($lists, $this->indents->indent($content))));
    }

    private function continuesAParagraph(MarkdownLineKind $kind, MarkdownLineKind $previous, string $withinItem): bool
    {
        // A line that continues a paragraph is lazy in CommonMark, so its indentation closes no list item.
        return MarkdownLineKind::Prose === $kind && MarkdownLineKind::Blank !== $previous && 0 === preg_match(self::COMMENT_START, $withinItem);
    }

    /**
     * @param list<int> $lists
     *
     * @return list<int>
     */
    private function openLists(MarkdownLineKind $kind, string $content, array $lists): array
    {
        return match (true) {
            in_array($kind, [MarkdownLineKind::ListItem, MarkdownLineKind::CodeItem], true) => [...$this->indents->within($lists, $this->indents->indent($content)), ...$this->indents->contentIndents($content)],
            // A heading, break or table indented to an item's content sits inside that item, so it keeps the item open.
            in_array($kind, [MarkdownLineKind::Heading, MarkdownLineKind::Break, MarkdownLineKind::Table, MarkdownLineKind::Prose], true) => $this->indents->within($lists, $this->indents->indent($content)),
            default => $lists,
        };
    }

    /**
     * @param array<int, list<int>> $listsByDepth
     * @param list<int>             $lists
     *
     * @return array<int, list<int>>
     */
    private function listsAfter(array $listsByDepth, int $depth, array $lists): array
    {
        // Because CommonMark ends a quote's own lists with the quote, only the lists around it stay open past it.
        $outer = array_filter($listsByDepth, static fn (int $listDepth): bool => $listDepth < $depth, ARRAY_FILTER_USE_KEY);
        $outer[$depth] = $lists;

        return $outer;
    }

    // Because "- > -   text" opens a quote and an item inside it on one line, the next line in that quote goes on at that inner item's content column. A line without both opens neither.
    /**
     * @param array<int, list<int>> $listsByDepth
     *
     * @return array<int, list<int>>
     */
    private function withInlineQuote(array $listsByDepth, string $content, int $depth): array
    {
        [$open] = new MarkdownContainers()->entered($content, []);
        $quotes = array_keys($open, null, true);
        $inner = [] === $quotes ? null : ($open[array_last($quotes) + 1] ?? null);

        if (null !== $inner) {
            $listsByDepth[$depth + count($quotes)] = [$inner];
        }

        return $listsByDepth;
    }
}
