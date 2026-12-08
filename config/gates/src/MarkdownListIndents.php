<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownListIndents
{
    private const string LIST_MARKER = '/^( *)([-*+]|\d{1,9}[.)])([ \t]*)/';

    private const string MARKER_PREFIX = '/^[ \t]*(?:(?:(?:[-*+]|\d{1,9}[.)])(?:[ \t]+|$)|>)[ \t]*)*/';

    // Because CommonMark 5.2 lets only an item with text, numbered 1 when ordered, interrupt a paragraph, other markers continue it.
    private const string INTERRUPTING_ITEM = '/^[ \t]*(?:[-*+]|0{0,8}1[.)])[ \t]+\S/';

    /**
     * @param list<int> $lists
     */
    public function startsItem(string $line, MarkdownLineKind $previous, array $lists): bool
    {
        // CommonMark reads a line four columns past the content of the item it stays in as indented code, or as lazy text when it continues a paragraph, so its marker starts no item.
        if (1 !== preg_match(MarkdownLineKinds::LIST_ITEM, $line) || $this->indent($line) >= $this->innermost($this->within($lists, $this->indent($line))) + 4) {
            return false;
        }

        // A marker left of the open item's content is the next item of a list, so it interrupts no paragraph.
        return !$previous->isText()
            || $this->indent($line) < $this->innermost($lists)
            || $this->interruptsAParagraph($line, $lists);
    }

    public function indent(string $line): int
    {
        $expanded = $this->expanded($line);

        return strlen($expanded) - strlen(ltrim($expanded, ' '));
    }

    public function contentIndent(string $listItem): int
    {
        $expanded = $this->expanded($listItem);
        preg_match(self::LIST_MARKER, $expanded, $parts);
        $gap = strlen($parts[3] ?? '');
        $empty = strlen($parts[0] ?? '') === strlen($expanded);

        // A gap of five or more columns starts indented code in the item, and an item that starts with a blank line has no gap, so in both its content starts one column after the marker (CommonMark 5.2).
        return strlen($parts[1] ?? '') + strlen($parts[2] ?? '') + ($empty || 0 === $gap || $gap > 4 ? 1 : $gap);
    }

    // Because "- - text" opens an item inside an item, the line opens one item per leading marker.
    /**
     * @return non-empty-list<int>
     */
    public function contentIndents(string $listItem): array
    {
        $content = $this->contentIndent($listItem);
        $rest = $this->afterMarker($listItem);

        return $this->startsANestedItem($rest)
            ? [$content, ...array_map(static fn (int $inner): int => $content + $inner, $this->contentIndents($rest))]
            : [$content];
    }

    public function afterMarker(string $listItem): string
    {
        return substr($this->expanded($listItem), $this->contentIndent($listItem));
    }

    public function afterMarkers(string $listItem): string
    {
        $rest = $this->afterMarker($listItem);

        return $this->startsANestedItem($rest) ? $this->afterMarkers($rest) : $rest;
    }

    public function startsANestedItem(string $content): bool
    {
        // A gap of five or more columns after a marker starts indented code, so only a marker right at the content starts an item.
        return 0 === $this->indent($content)
            && 1 === preg_match(MarkdownLineKinds::LIST_ITEM, $content)
            && 0 === preg_match(MarkdownLineKinds::THEMATIC_BREAK, $content);
    }

    // Because "- > - ### Detail" nests items and quotes in any order, every quote marker and the item markers after it are read off together.
    /**
     * @return array{int, string}
     */
    public function afterQuotes(string $content): array
    {
        if (1 !== preg_match(MarkdownPage::QUOTE_MARKER, $content, $marker)) {
            return [0, $content];
        }

        $rest = substr($content, strlen($marker[0]));
        $atMarker = (string) preg_replace('/^ {0,3}/', '', $rest);
        [$quotes, $inner] = $this->afterQuotes($this->startsANestedItem($atMarker) ? $this->afterMarkers($atMarker) : $rest);

        return [$quotes + 1, $inner];
    }

    public function marker(string $listItem): string
    {
        return rtrim(substr($this->expanded($listItem), 0, $this->contentIndent($listItem)));
    }

    public function opensWithCode(string $listItem): bool
    {
        preg_match(self::LIST_MARKER, $this->expanded($listItem), $parts);

        // CommonMark 5.2 reads a gap of five or more columns after the marker as indented code, so such a first line is no prose.
        return strlen($parts[3] ?? '') > 4 && '' !== trim($this->afterMarker($listItem));
    }

    /**
     * @param list<int> $lists
     *
     * @return list<int>
     */
    public function within(array $lists, int $column): array
    {
        return array_values(array_filter($lists, static fn (int $content): bool => $content <= $column));
    }

    /**
     * @param list<int> $lists
     */
    public function innermost(array $lists): int
    {
        return [] === $lists ? 0 : array_last($lists);
    }

    public function outdented(string $line, int $columns): string
    {
        return substr($this->expanded($line), min($columns, $this->indent($line)));
    }

    // Because CommonMark 2.2 expands a tab to the next multiple of four columns where it sets structure, the summary expands the markers and their gaps too; the limits expand only the indent, as before.
    public function tabsExpanded(string $line): string
    {
        preg_match(self::MARKER_PREFIX, $line, $match);
        $prefix = $match[0] ?? '';
        $columns = '';

        foreach (str_split($prefix) as $character) {
            $columns .= "\t" === $character ? str_repeat(' ', 4 - strlen($columns) % 4) : $character;
        }

        return $columns.substr($line, strlen($prefix));
    }

    /**
     * @param list<int> $lists
     */
    private function interruptsAParagraph(string $line, array $lists): bool
    {
        // Four columns past the open item's content is indented code, which cannot interrupt a paragraph, so the line continues it.
        return $this->indent($line) < $this->innermost($lists) + 4 && 1 === preg_match(self::INTERRUPTING_ITEM, $line);
    }

    private function expanded(string $line): string
    {
        $leading = strspn($line, " \t");
        $columns = '';

        foreach (str_split(substr($line, 0, $leading)) as $character) {
            $columns .= "\t" === $character ? str_repeat(' ', 4 - strlen($columns) % 4) : ' ';
        }

        return $columns.substr($line, $leading);
    }
}
