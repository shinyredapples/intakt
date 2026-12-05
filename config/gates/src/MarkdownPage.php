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

    /** @var array<int, MarkdownLineKind> */
    private array $kinds;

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
        $kinds = new MarkdownLineKinds(new MarkdownListIndents())->of($depths, $contents, $this->tableRows());

        // A blanked fence still holds content, so a fenced block before "In short" means the summary does not open the page.
        $this->kinds = array_replace($kinds, array_intersect_key(array_fill_keys($fencedLines, MarkdownLineKind::Code), $kinds));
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
        $headingsInItems = new MarkdownLineKinds(new MarkdownListIndents())->headingsInItems($this->depths, $this->contents, $this->tableRows());

        return new MarkdownSummaryReader($this->depths, $this->contents, $this->kinds, $headingsInItems, new MarkdownComments($this->contents, $this->kinds, $this->depths))->summary();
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
