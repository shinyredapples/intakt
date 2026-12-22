<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// Where a line of Markdown stands, read line by line as CommonMark and GitHub's tables do, because a backtick pairs only inside its own block. In doubt a line counts as prose, because a needless pair of backticks shows and a missed reference links.
final readonly class MarkdownPlace
{
    private const string QUOTE = '/^ {0,3}>[ \t]?/';
    private const string LIST_ITEM = '/^( {0,3}(?:[-*+]|(\d{1,9})[.)]))([ \t]*)(.*)$/s';
    private const string FENCE = '/^ {0,3}(`{3,}(?=[^`]*$)|~{3,})/';
    private const string CLOSING_FENCE = '/^ {0,3}(`{3,}|~{3,})[ \t]*$/';
    private const string HEADING = '/^ {0,3}#{1,6}(?:[ \t]|$)/';
    private const string THEMATIC_BREAK = '/^ {0,3}([-*_])(?:[ \t]*\1){2,}[ \t]*$/';
    private const string SETEXT_UNDERLINE = '/^ {0,3}(?:=+|-+)[ \t]*$/';
    private const string DELIMITER_ROW = '/^\|?[ \t]*:?-+:?[ \t]*(?:\|[ \t]*:?-+:?[ \t]*)*\|?[ \t]*$/';
    // The HTML blocks of https://spec.commonmark.org/0.31.2/#html-blocks by opener and the text that ends them; an empty end is a blank line.
    private const array HTML_BLOCKS = [
        '/^ {0,3}<(pre|script|style|textarea)(?=[ \t>]|$)/i' => '</$1>',
        '/^ {0,3}<!(?=--)/' => '-->',
        '/^ {0,3}<\?/' => '?>',
        '/^ {0,3}<!\[CDATA\[/' => ']]>',
        '/^ {0,3}<![A-Za-z]/' => '>',
        '/^ {0,3}<\/?(?:address|article|aside|base|basefont|blockquote|body|caption|center|col|colgroup|dd|details|dialog|dir|div|dl|dt|fieldset|figcaption|figure|footer|form|frame|frameset|h[1-6]|head|header|hr|html|iframe|legend|li|link|main|menu|menuitem|nav|noframes|ol|optgroup|option|p|param|search|section|summary|table|tbody|td|tfoot|th|thead|title|tr|track|ul)(?:[ \t]|\/?>|$)/i' => '',
    ];
    private const string LONE_TAG = '/^ {0,3}'.InlineMarkdown::TAG.'[ \t]*$/';

    /**
     * @param list<int> $items the content columns of the open list items
     */
    private function __construct(
        public MarkdownLine $kind,
        public bool $continues = false,
        private int $quotes = 0,
        private array $items = [],
        private ?string $fence = null,
        private ?string $htmlEnd = null,
    ) {
    }

    public static function atTheStart(): self
    {
        return new self(MarkdownLine::Blank);
    }

    public function after(string $line, string $next): self
    {
        $line = rtrim($line, "\r\n");
        $isVerbatim = null !== $this->fence || null !== $this->htmlEnd;
        // A ">" past the depth of an open fence or HTML block is its content.
        [$quotes, $content] = $this->unquoted($line, $isVerbatim ? $this->quotes : PHP_INT_MAX);

        if ($quotes !== $this->quotes) {
            return $this->atAnotherDepth($quotes, $content, $next);
        }

        $open = $this->itemsHolding($content);

        return $isVerbatim && $open === $this->items ? $this->inTheOpenBlock($content) : $this->read($content, $next);
    }

    /**
     * @return array{int, string}
     */
    private function unquoted(string $line, int $deepest): array
    {
        $depth = 0;

        while ($depth < $deepest && 1 === preg_match(self::QUOTE, $line, $marker)) {
            $line = substr($line, strlen($marker[0]));
            ++$depth;
        }

        return [$depth, $line];
    }

    // Text right after a quoted paragraph continues it without its marker (https://spec.commonmark.org/0.31.2/#lazy-continuation-line), so a code span may run on into it.
    private function atAnotherDepth(int $quotes, string $content, string $next): self
    {
        $fresh = clone(self::atTheStart(), ['quotes' => $quotes]);
        $read = $fresh->read($content, $next);
        $isLazy = $quotes < $this->quotes && MarkdownLine::Paragraph === $this->kind && [] === $read->items && in_array($read->kind, [MarkdownLine::Paragraph, MarkdownLine::Row], true);

        return $isLazy ? clone($this, ['continues' => true]) : $read;
    }

    /**
     * @return list<int>
     */
    private function itemsHolding(string $content): array
    {
        $indent = $this->indentOf($content);

        return '' === trim($content) ? $this->items : array_values(array_filter($this->items, static fn (int $column): bool => $column <= $indent));
    }

    private function indentOf(string $content): int
    {
        return strspn($this->withSpacesForTabs($content), ' ');
    }

    private function withSpacesForTabs(string $content): string
    {
        $columns = '';

        for ($at = 0; $at < strspn($content, " \t"); ++$at) {
            $columns .= "\t" === $content[$at] ? str_repeat(' ', 4 - strlen($columns) % 4) : ' ';
        }

        return $columns.ltrim($content, " \t");
    }

    private function inTheOpenBlock(string $content): self
    {
        if (null !== $this->fence) {
            return clone($this, ['continues' => true, 'fence' => $this->closesTheFence($this->inItem($content, $this->items)) ? null : $this->fence]);
        }

        $ends = '' === $this->htmlEnd ? '' === trim($content) : false !== stripos($content, (string) $this->htmlEnd);

        return clone($this, ['continues' => true, 'htmlEnd' => $ends ? null : $this->htmlEnd]);
    }

    private function closesTheFence(string $content): bool
    {
        return 1 === preg_match(self::CLOSING_FENCE, $content, $closing) && $closing[1][0] === $this->fence[0] && strlen($closing[1]) >= strlen((string) $this->fence);
    }

    /**
     * @param list<int> $items
     */
    private function inItem(string $content, array $items): string
    {
        $spaced = $this->withSpacesForTabs($content);

        return substr($spaced, min(array_last($items) ?? 0, strspn($spaced, ' ')));
    }

    private function read(string $content, string $next): self
    {
        if ('' === trim($content)) {
            return new self(MarkdownLine::Blank, quotes: $this->quotes, items: $this->items);
        }

        $items = $this->itemsHolding($content);
        $inner = $this->inItem($content, $items);
        $isInItsItem = $items === $this->items;

        if (MarkdownLine::Paragraph === $this->kind && $isInItsItem && 1 === preg_match(self::SETEXT_UNDERLINE, $inner)) {
            return new self(MarkdownLine::Alone, true, $this->quotes, $items);
        }

        if ($this->startsAnItem($inner, $isInItsItem)) {
            return $this->firstLineOfAnItem($inner, $items, $next);
        }

        $own = $this->ownBlock($inner, $items) ?? $this->tableRow($inner, $items, $next);

        // A paragraph's next line stays in its item at any indent (https://spec.commonmark.org/0.31.2/#lazy-continuation-line).
        return $own ?? (MarkdownLine::Paragraph === $this->kind ? clone($this, ['continues' => true]) : $this->opened(strspn($inner, ' ') < 4 ? MarkdownLine::Paragraph : MarkdownLine::Alone, $items));
    }

    // Only an item with text, numbered 1 when ordered, interrupts a paragraph (https://spec.commonmark.org/0.31.2/#list-items), while a marker left of the open item's text starts the next item.
    private function startsAnItem(string $inner, bool $isInItsItem): bool
    {
        if (1 !== preg_match(self::LIST_ITEM, $inner, $item) || ('' === $item[3] && '' !== $item[4]) || 1 === preg_match(self::THEMATIC_BREAK, $inner)) {
            return false;
        }

        return MarkdownLine::Paragraph !== $this->kind || !$isInItsItem || ('' !== $item[4] && in_array($item[2], ['', '1'], true));
    }

    /**
     * @param list<int> $items
     */
    private function firstLineOfAnItem(string $inner, array $items, string $next): self
    {
        preg_match(self::LIST_ITEM, $this->withSpacesForTabs($inner), $item);
        $gap = strlen(str_replace("\t", '    ', $item[3] ?? ''));
        // Five or more columns after the marker start indented code in the item (https://spec.commonmark.org/0.31.2/#list-items).
        $width = strlen($item[1] ?? '') + ($gap > 4 || '' === ($item[4] ?? '') ? 1 : $gap);
        $column = (array_last($items) ?? 0) + $width;
        $inside = new self(MarkdownLine::Blank, quotes: $this->quotes, items: [...$items, $column]);

        // Read at the item's own column, because the item's text may start a fence, a table or another item.
        return $inside->read(str_repeat(' ', $column + ($gap > 4 ? $gap - 1 : 0)).($item[4] ?? ''), $next);
    }

    /**
     * @param list<int> $items
     */
    private function ownBlock(string $inner, array $items): ?self
    {
        if (1 === preg_match(self::FENCE, $inner, $fence)) {
            return new self(MarkdownLine::Code, false, $this->quotes, $items, $fence[1]);
        }

        $end = $this->endOfTheHtmlOpenedBy($inner);

        if (null !== $end) {
            return new self(MarkdownLine::Html, false, $this->quotes, $items, null, $end[0]);
        }

        return 1 === preg_match(self::HEADING, $inner) || 1 === preg_match(self::THEMATIC_BREAK, $inner) ? $this->opened(MarkdownLine::Alone, $items) : null;
    }

    // The text that ends the block, none when the opening line holds it already.
    /**
     * @return array{?string}|null
     */
    private function endOfTheHtmlOpenedBy(string $inner): ?array
    {
        foreach (self::HTML_BLOCKS as $opener => $end) {
            if (1 === preg_match($opener, $inner, $match)) {
                $end = str_replace('$1', $match[1] ?? '', $end);

                return ['' !== $end && false !== stripos($inner, $end, strlen($match[0])) ? null : $end];
            }
        }

        // Any other tag alone on its line opens a block too, but interrupts no paragraph.
        return MarkdownLine::Paragraph !== $this->kind && 1 === preg_match(self::LONE_TAG, $inner) ? [''] : null;
    }

    /**
     * @param list<int> $items
     */
    private function opened(MarkdownLine $kind, array $items): self
    {
        return new self($kind, false, $this->quotes, $items);
    }

    // A table runs from a header row above a delimiter row of as many cells to the next blank line or other block, also over rows without a "|" (https://github.github.com/gfm/#tables-extension-).
    /**
     * @param list<int> $items
     */
    private function tableRow(string $inner, array $items, string $next): ?self
    {
        $delimiter = trim($next, " \t\r\n>");
        $isHeader = str_contains($delimiter, '|') && 1 === preg_match(self::DELIMITER_ROW, $delimiter) && $this->cellsIn($inner) === $this->cellsIn($delimiter);

        return $isHeader || MarkdownLine::Row === $this->kind ? $this->opened(MarkdownLine::Row, $items) : null;
    }

    private function cellsIn(string $row): int
    {
        $row = trim($row);
        $edges = preg_match_all('/(?<!\\\\)\|/', $row);

        return $edges + 1 - (str_starts_with($row, '|') ? 1 : 0) - (1 === preg_match('/.(?<!\\\\)\|$/', $row) ? 1 : 0);
    }
}
