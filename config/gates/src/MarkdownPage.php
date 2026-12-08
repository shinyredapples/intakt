<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownPage
{
    public const string QUOTE_MARKER = '/^ {0,3}>[ \t]?/';

    private const string CELL_BORDER = '/(?<!\\\\)\|/';

    public const string FRAMED_LINE = '/^[ \t]*\|.*(?<!\\\\)\|[ \t]*$/';

    /** @var list<int> */
    private array $depths;

    /** @var list<string> */
    private array $contents;

    /** @var list<int> */
    private array $quoteIndents;

    /** @var list<string> */
    private array $lines;

    /** @var array<int, MarkdownLineKind> */
    private array $kinds;

    /** @var array<int, MarkdownLineKind> */
    private array $fenced;

    /** @var array<int, int> */
    private array $fenceIndents;

    /** @var array<int, string> */
    private array $fencedItems;

    /**
     * @param list<string>       $blankedLines
     * @param array<int, string> $fencedLines
     */
    public function __construct(
        public string $path,
        array $blankedLines,
        private array $fencedLines = [],
        private ?self $shown = null,
    ) {
        $depths = [];
        $contents = [];
        $quoteIndents = [];
        $indents = new MarkdownListIndents();

        foreach ($blankedLines as $line) {
            [$depths[], $contents[]] = $this->unquoted($line);
            $quoteIndents[] = strspn($line, ' ');
        }

        $this->depths = $depths;
        $this->contents = $contents;
        $this->quoteIndents = $quoteIndents;
        $this->lines = $blankedLines;
        $this->fenced = array_map(static fn (): MarkdownLineKind => MarkdownLineKind::Code, $fencedLines);
        // Because a fence indented less than an item's content ends that item, its blanked lines keep their indentation for the list reading.
        $this->fenceIndents = array_map($indents->indent(...), array_filter($fencedLines, static fn (string $line): bool => '' !== trim($line)));
        $this->fencedItems = array_map(rtrim(...), array_filter($fencedLines, static fn (int $index): bool => '' !== trim($blankedLines[$index] ?? ''), ARRAY_FILTER_USE_KEY));
        $this->kinds = $this->kindsOf($contents, MarkdownHeadingReading::Line);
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
        // Because a tab after "> -" advances to a column counted from the start of the line, the summary expands tabs before any ">" is stripped; the limits read the lines as they are, so they measure no less than before the summary rule.
        $expanded = array_map(new MarkdownListIndents()->expanded(...), $this->lines);

        return match (true) {
            $this->shown instanceof self => $this->shown->summary(),
            $expanded !== $this->lines => new self($this->path, $expanded, $this->fencedLines)->summary(),
            default => $this->summaryOfLines(),
        };
    }

    private function summaryOfLines(): ?MarkdownSummary
    {
        $comments = new MarkdownComments($this->contents, $this->kindsOf($this->contents), $this->depths, $this->lineKinds()->itemColumns($this->depths, $this->contents, $this->tableRows($this->contents)), $this->lines);
        // Because a comment holds no Markdown, a list marker inside it opens no item that would take in the heading below it.
        $shown = array_map(static fn (int $index, string $content): string => $comments->hides($index) ? '' : $content, array_keys($this->contents), $this->contents);
        $kinds = $this->kindsOf($shown);
        $headingsInItems = $this->lineKinds()->headingsInItems($this->depths, $shown, $this->tableRows($shown));
        $itemColumns = $this->lineKinds()->itemColumns($this->depths, $shown, $this->tableRows($shown));
        $shownComments = new MarkdownComments($this->contents, $kinds, $this->depths, $itemColumns, $this->lines);

        return new MarkdownSummaryReader($this->depths, $this->contents, $kinds, $headingsInItems, $shownComments, $itemColumns, new MarkdownSetextHeadings($this->lines, $kinds, $shownComments))->summary();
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
     * @param list<string> $contents
     *
     * @return array<int, MarkdownLineKind>
     */
    private function kindsOf(array $contents, MarkdownHeadingReading $headings = MarkdownHeadingReading::ItemContent): array
    {
        $kinds = $this->lineKinds($headings)->of($this->depths, $contents, $this->tableRows($contents));

        // A blanked fence still holds content, so a fenced block before "In short" means the summary does not open the page.
        return array_replace($kinds, array_intersect_key($this->fenced, $kinds));
    }

    private function lineKinds(MarkdownHeadingReading $headings = MarkdownHeadingReading::ItemContent): MarkdownLineKinds
    {
        return new MarkdownLineKinds(new MarkdownListIndents(), $this->quoteIndents, $this->fenceIndents, $this->fencedItems, $headings);
    }

    /**
     * @param list<string> $contents
     *
     * @return array<int, true>
     */
    private function tableRows(array $contents): array
    {
        $rows = [];

        foreach ($contents as $index => $content) {
            if (isset($rows[$index])) {
                continue;
            }

            if ($this->startsATable($contents, $index)) {
                $rows += $this->tableFrom($contents, $index);

                continue;
            }

            // A framed line without a delimiter row marks only itself, so the prose after a one-row highlights fragment still counts.
            if (1 === preg_match(self::FRAMED_LINE, $content) && 0 === preg_match(MarkdownLineKinds::INDENTED_CODE, $content)) {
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

        return [...$paragraphs, new MarkdownParagraph($text, new MarkdownWords()->in($text), $start + 1)];
    }

    private function textOf(int $index): string
    {
        $content = $this->contents[$index];

        return MarkdownLineKind::ListItem === $this->kinds[$index] ? (preg_replace(MarkdownLineKinds::LIST_ITEM, '', $content) ?? $content) : $content;
    }

    private function wordsOfLine(int $index): int
    {
        return MarkdownLineKind::Code === $this->kinds[$index] ? 0 : new MarkdownWords()->in($this->textOf($index));
    }

    /**
     * @param list<string> $contents
     */
    private function startsATable(array $contents, int $header): bool
    {
        $delimiter = $header + 1;

        if (!isset($contents[$delimiter]) || $this->depths[$header] !== $this->depths[$delimiter]) {
            return false;
        }

        return 1 === preg_match(self::CELL_BORDER, $contents[$header])
            && !$this->startsABlock($contents[$header])
            && 0 === preg_match(MarkdownLineKinds::INDENTED_CODE, $contents[$header])
            && 1 === preg_match(self::CELL_BORDER, $contents[$delimiter])
            && new MarkdownDelimiterRow()->delimits($contents[$header], $contents[$delimiter]);
    }

    /**
     * @param list<string> $contents
     *
     * @return array<int, true>
     */
    private function tableFrom(array $contents, int $header): array
    {
        $rows = [$header => true, $header + 1 => true];

        for ($row = $header + 2; $this->continuesTable($contents, $header, $row); ++$row) {
            $rows[$row] = true;
        }

        return $rows;
    }

    private function startsABlock(string $content): bool
    {
        return 1 === preg_match(MarkdownLineKinds::HEADING, $content) || 1 === preg_match(MarkdownLineKinds::LIST_ITEM, $content);
    }

    /**
     * @param list<string> $contents
     */
    private function continuesTable(array $contents, int $header, int $row): bool
    {
        if (!isset($contents[$row]) || '' === trim($contents[$row])) {
            return false;
        }

        // A quoted line after a table is a quote of its own, so its words are measured.
        if ($this->depths[$row] !== $this->depths[$header]) {
            return false;
        }

        return !$this->startsABlock($contents[$row]) && 0 === preg_match(MarkdownLineKinds::THEMATIC_BREAK, $contents[$row]);
    }
}
