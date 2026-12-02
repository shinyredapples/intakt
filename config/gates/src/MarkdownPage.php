<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownPage
{
    public const string QUOTE_MARKER = '/^ {0,3}>[ \t]?/';

    // CommonMark: a closing run of hashes counts only after a space, so "In short###" is another heading.
    private const string SUMMARY_HEADING = '/^ {0,3}#{1,6}[ \t]+In short(?:[ \t]+#*)?[ \t]*$/i';

    private const string CELL_BORDER = '/(?<!\\\\)\|/';

    public const string FRAMED_LINE = '/^[ \t]*\|.*(?<!\\\\)\|[ \t]*$/';

    private const string WORD = '/[\p{L}\p{N}]/u';

    // Because in CommonMark a line opening with "<!--" starts an HTML block that runs to the line holding "-->", so the lines between are hidden.
    private const string COMMENT_BLOCK = '/^ {0,3}<!--/';

    private const string CLOSED_COMMENT = '/<!--.*?-->/';

    private const string COMMENT_END = '-->';

    /** @var list<int> */
    private array $depths;

    /** @var list<string> */
    private array $contents;

    /** @var array<int, MarkdownLineKind> */
    private array $kinds;

    /** @var array<int, true> */
    private array $headingsInItems;

    /** @var array<int, string> */
    private array $visible;

    /** @var array<int, true> */
    private array $commented;

    /**
     * @param list<string> $blankedLines
     * @param list<int>    $fencedLines
     */
    public function __construct(
        public string $path,
        array $blankedLines,
        array $fencedLines = [],
    ) {
        $depths = [];
        $contents = [];

        foreach ($blankedLines as $line) {
            [$depths[], $contents[]] = $this->unquoted($line);
        }

        $this->depths = $depths;
        $this->contents = $contents;
        $lineKinds = new MarkdownLineKinds(new MarkdownListIndents());
        $tableRows = $this->tableRows();
        $kinds = $lineKinds->of($depths, $contents, $tableRows);

        // A blanked fence still holds content, so a fenced block before "In short" means the summary does not open the page.
        $this->kinds = array_replace($kinds, array_intersect_key(array_fill_keys($fencedLines, MarkdownLineKind::Code), $kinds));
        $this->headingsInItems = $lineKinds->headingsInItems($depths, $contents, $tableRows);
        [$this->visible, $this->commented] = $this->withoutComments();
    }

    /**
     * @return list<MarkdownParagraph>
     */
    public function paragraphs(): array
    {
        $paragraphs = [];
        $lines = [];
        $start = 0;
        $openDepth = 0;

        foreach ($this->kinds as $index => $kind) {
            // CommonMark keeps a prose line right after a paragraph in it, also as the lazy continuation of a quoted paragraph.
            if (MarkdownLineKind::Prose === $kind && [] !== $lines && $this->depths[$index] <= $openDepth) {
                $lines[] = $this->contents[$index];

                continue;
            }

            $paragraphs = $this->withParagraph($paragraphs, $lines, $start);
            $lines = in_array($kind, [MarkdownLineKind::Prose, MarkdownLineKind::ListItem], true) ? [$this->textOf($index)] : [];
            $start = $index;
            $openDepth = $this->depths[$index];
        }

        return $this->withParagraph($paragraphs, $lines, $start);
    }

    public function words(): int
    {
        $words = 0;

        foreach (array_keys($this->kinds) as $index) {
            $words += $this->wordsOfLine($index);
        }

        return $words;
    }

    public function summary(): ?MarkdownSummary
    {
        foreach ($this->contents as $index => $content) {
            if ($this->isOwnHeading($index) && 1 === preg_match(self::SUMMARY_HEADING, $content)) {
                return new MarkdownSummary($this->sectionWords($index), $this->opensPageAt($index));
            }
        }

        return null;
    }

    // Because a reader sees a heading in a quote, list item, code block or comment as part of that block, only the page's own headings count.
    private function isOwnHeading(int $index): bool
    {
        return MarkdownLineKind::Heading === $this->kinds[$index]
            && 0 === $this->depths[$index]
            && !isset($this->headingsInItems[$index])
            && !isset($this->commented[$index]);
    }

    /**
     * @return array{array<int, string>, array<int, true>}
     */
    private function withoutComments(): array
    {
        $visible = [];
        $commented = [];
        $open = false;

        foreach ($this->contents as $index => $text) {
            if ($open) {
                $commented[$index] = true;
                $end = strpos($text, self::COMMENT_END);
                $open = false === $end;
                $text = $open ? '' : substr($text, $end + strlen(self::COMMENT_END));
            } elseif (MarkdownLineKind::Code === $this->kinds[$index]) {
                $visible[$index] = '';

                continue;
            }

            $text = preg_replace(self::CLOSED_COMMENT, '', $text) ?? $text;

            if (!$open && !isset($commented[$index]) && 1 === preg_match(self::COMMENT_BLOCK, $text)) {
                $open = true;
                $text = '';
            }

            $visible[$index] = $text;
        }

        return [$visible, $commented];
    }

    /**
     * @return array{int, string}
     */
    private function unquoted(string $line): array
    {
        $depth = 0;

        while (1 === preg_match(self::QUOTE_MARKER, $line, $marker)) {
            $line = substr($line, strlen($marker[0]));
            ++$depth;
        }

        return [$depth, rtrim($line)];
    }

    /**
     * @return array<int, true>
     */
    private function tableRows(): array
    {
        $rows = [];

        foreach (array_keys($this->contents) as $index) {
            if (isset($rows[$index])) {
                continue;
            }

            if ($this->startsATable($index)) {
                $rows += $this->tableFrom($index);

                continue;
            }

            // A framed line without a delimiter row marks only itself, so the prose after a one-row highlights fragment still counts.
            if (1 === preg_match(self::FRAMED_LINE, $this->contents[$index]) && 0 === preg_match(MarkdownLineKinds::INDENTED_CODE, $this->contents[$index])) {
                $rows[$index] = true;
            }
        }

        return $rows;
    }

    /**
     * @param list<MarkdownParagraph> $paragraphs
     * @param list<string>            $lines
     *
     * @return list<MarkdownParagraph>
     */
    private function withParagraph(array $paragraphs, array $lines, int $start): array
    {
        if ([] === $lines) {
            return $paragraphs;
        }

        $text = trim(preg_replace('/\s+/u', ' ', implode(' ', $lines)) ?? '');

        return [...$paragraphs, new MarkdownParagraph($text, $this->wordsIn($text), $start + 1)];
    }

    private function textOf(int $index): string
    {
        $content = $this->contents[$index];

        return MarkdownLineKind::ListItem === $this->kinds[$index] ? (preg_replace(MarkdownLineKinds::LIST_ITEM, '', $content) ?? $content) : $content;
    }

    private function wordsOfLine(int $index): int
    {
        return MarkdownLineKind::Code === $this->kinds[$index] ? 0 : $this->wordsIn($this->textOf($index));
    }

    private function sectionWords(int $heading): int
    {
        $level = $this->headingLevel($heading);
        $words = 0;

        foreach (array_keys(array_slice($this->kinds, $heading + 1, preserve_keys: true)) as $index) {
            // Only a heading of the page ends the section, so an oversized summary cannot hide behind a quoted heading.
            if ($this->isOwnHeading($index) && $this->headingLevel($index) <= $level) {
                break;
            }

            $words += $this->visibleWordsOfLine($index);
        }

        return $words;
    }

    // Summary text is what a reader sees, so headings, code and comments hold none of its words.
    private function visibleWordsOfLine(int $index): int
    {
        $kind = $this->kinds[$index];

        if (!isset($this->commented[$index]) && in_array($kind, [MarkdownLineKind::Code, MarkdownLineKind::Heading], true)) {
            return 0;
        }

        $text = $this->visible[$index];

        return $this->wordsIn(MarkdownLineKind::ListItem === $kind ? (preg_replace(MarkdownLineKinds::LIST_ITEM, '', $text) ?? $text) : $text);
    }

    private function opensPageAt(int $heading): bool
    {
        $before = array_values(array_filter(
            array_keys(array_slice($this->kinds, 0, $heading, preserve_keys: true)),
            fn (int $index): bool => !$this->isUnseen($index),
        ));

        return [] === $before || (1 === count($before) && $this->isOwnHeading($before[0]));
    }

    // Because a reader sees nothing of a blank or comment-only line but sees a code block even when it is blanked here, only code stays in the way.
    private function isUnseen(int $index): bool
    {
        return (MarkdownLineKind::Code !== $this->kinds[$index] || isset($this->commented[$index])) && '' === trim($this->visible[$index]);
    }

    private function startsATable(int $header): bool
    {
        $delimiter = $header + 1;

        if (!isset($this->contents[$delimiter]) || $this->depths[$header] !== $this->depths[$delimiter]) {
            return false;
        }

        return 1 === preg_match(self::CELL_BORDER, $this->contents[$header])
            && !$this->startsABlock($this->contents[$header])
            && 0 === preg_match(MarkdownLineKinds::INDENTED_CODE, $this->contents[$header])
            && 1 === preg_match(self::CELL_BORDER, $this->contents[$delimiter])
            && new MarkdownDelimiterRow()->delimits($this->contents[$header], $this->contents[$delimiter]);
    }

    /**
     * @return array<int, true>
     */
    private function tableFrom(int $header): array
    {
        $rows = [$header => true, $header + 1 => true];

        for ($row = $header + 2; $this->continuesTable($header, $row); ++$row) {
            $rows[$row] = true;
        }

        return $rows;
    }

    private function wordsIn(string $text): int
    {
        $tokens = preg_split('/\s+/u', trim($text), flags: PREG_SPLIT_NO_EMPTY);

        return false === $tokens ? 0 : count(array_filter($tokens, static fn (string $token): bool => 1 === preg_match(self::WORD, $token)));
    }

    private function headingLevel(int $index): int
    {
        return 1 === preg_match(MarkdownLineKinds::HEADING, $this->contents[$index], $marks) ? strlen($marks[1]) : 0;
    }

    private function startsABlock(string $content): bool
    {
        return 1 === preg_match(MarkdownLineKinds::HEADING, $content) || 1 === preg_match(MarkdownLineKinds::LIST_ITEM, $content);
    }

    private function continuesTable(int $header, int $row): bool
    {
        if (!isset($this->contents[$row]) || '' === trim($this->contents[$row])) {
            return false;
        }

        // A quoted line after a table is a quote of its own, so its words are measured.
        if ($this->depths[$row] !== $this->depths[$header]) {
            return false;
        }

        return !$this->startsABlock($this->contents[$row]) && 0 === preg_match(MarkdownLineKinds::THEMATIC_BREAK, $this->contents[$row]);
    }
}
