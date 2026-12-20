<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownProse
{
    private const array BLOCK_STARTS = [MarkdownLineKinds::HEADING, MarkdownLineKinds::LIST_ITEM, MarkdownLineKinds::THEMATIC_BREAK];

    // Because GFM ends inline content at a heading, a setext underline, a thematic break and an HTML block start, a code span never reaches into or out of such a line.
    private const array LINES_OF_THEIR_OWN = [MarkdownLineKinds::HEADING, MarkdownLineKinds::THEMATIC_BREAK, '/^ {0,3}(?:=+|-+)[ \t]*$/', '/^ {0,3}<[A-Za-z\/!?]/'];

    // Because GitHub splits a table row into cells before it reads code spans, a table row is read cell by cell at its unescaped "|".
    private const string CELL_EDGE = '/(?<!\\\\)\|/';

    private const string LINE_ENDING = '/\r\n|\r|\n/';

    private const string DELIMITER_ROW = '/^ {0,3}\|?[ \t]*:?-+:?[ \t]*(?:\|[ \t]*:?-+:?[ \t]*)*\|?[ \t]*$/';

    public function __construct(
        private MarkdownCodeBlocks $codeBlocks,
        private MarkdownQuotes $quotes,
    ) {
    }

    /**
     * @return list<array<int, string>>
     */
    public function paragraphs(string $text): array
    {
        $paragraphs = [];

        // Because CommonMark ends a line at "\r\n" and at a lone "\r" too, a carriage return left on a line would hide a delimiter row or a block start.
        foreach ($this->quoteRuns(preg_split(self::LINE_ENDING, $text) ?: [$text]) as $run) {
            $paragraphs = [...$paragraphs, ...$this->paragraphsOf($run)];
        }

        return $paragraphs;
    }

    // Because a code block ends with its quote, each run at one quote depth is read alone, and because a deeper ">" in an open fence or comment block is content, it stays in the run.
    /**
     * @param list<string> $lines
     *
     * @return list<array<int, string>>
     */
    private function quoteRuns(array $lines): array
    {
        $runs = [];
        $depth = null;
        $position = $this->codeBlocks->start();
        $html = MarkdownHtmlBlock::outside();

        foreach ($lines as $index => $line) {
            $verbatim = null !== $depth && ($html->isOpen() || null !== $position->fence);
            [$lineDepth, $content] = $verbatim ? $this->quotes->unquoted($line, $depth) : $this->quotes->unquoted($line);

            if ($lineDepth !== $depth) {
                $runs[] = [];
                $depth = $lineDepth;
                $position = $this->codeBlocks->start();
                $html = MarkdownHtmlBlock::outside();
            }

            [$position, $html] = $this->codeAndHtmlAfter($content, $position, $html);
            $runs[array_key_last($runs)][$index + 1] = $content;
        }

        return $runs;
    }

    /**
     * @param array<int, string> $run
     *
     * @return list<array<int, string>>
     */
    private function paragraphsOf(array $run): array
    {
        $paragraphs = [[]];
        $html = MarkdownHtmlBlock::outside();
        $afterOwnLine = false;
        $lines = $this->outsideCode($run);
        $tableRows = $this->tableRows($lines);

        foreach ($lines as $number => $line) {
            [$inBlock, $ownLine, $cells] = $this->lineAfter($line, $html, $tableRows[$number] ? $this->cellsOf($line) : [$line]);

            // Because a code span never reaches past its block, a blank line, a new block, a line of its own, a table row or the line after one ends the text it may span.
            if (!$inBlock && ($ownLine || $tableRows[$number] || $afterOwnLine || $this->startsABlock($line))) {
                $paragraphs[] = [];
            }

            $paragraphs = $this->withCells($paragraphs, $number, $cells);
            $afterOwnLine = $inBlock || $ownLine || $tableRows[$number];
            $html = $html->after($line);
        }

        return array_values(array_filter(array_map($this->withoutBlankLines(...), $paragraphs)));
    }

    // Because an HTML block's lines are HTML, a fence marker inside it opens no code block, so code is only read outside HTML blocks.
    /**
     * @param array<int, string> $run
     *
     * @return array<int, string>
     */
    private function outsideCode(array $run): array
    {
        $position = $this->codeBlocks->start();
        $html = MarkdownHtmlBlock::outside();

        foreach ($run as $number => $line) {
            $inBlock = $html->holds($line);
            [$position, $html] = $this->codeAndHtmlAfter($line, $position, $html);
            $run[$number] = !$inBlock && MarkdownLineKind::Code === $position->kind ? '' : $line;
        }

        return $run;
    }

    // Because a fence marker inside an HTML block is HTML and an HTML opening inside code is code, every pass reads both through this one step.
    /**
     * @return array{MarkdownFencePosition, MarkdownHtmlBlock}
     */
    private function codeAndHtmlAfter(string $line, MarkdownFencePosition $position, MarkdownHtmlBlock $html): array
    {
        if ($html->holds($line)) {
            return [$position, $html->after($line)];
        }

        $position = $this->codeBlocks->after($line, $position);

        return [$position, MarkdownLineKind::Code === $position->kind ? MarkdownHtmlBlock::outside() : MarkdownHtmlBlock::outside()->after($line)];
    }

    // Because GFM opens a table only at a header row followed by a delimiter row with as many cells, and then reads every line up to a blank line or the start of another block (a heading, a thematic break, a list item, an HTML block; a fence is blank here and a quote marker starts another run) as a row of its own, even one without "|", no code span spans two of them; a "|" outside a table is text.
    /**
     * @param array<int, string> $lines
     *
     * @return array<int, bool>
     */
    private function tableRows(array $lines): array
    {
        $rows = [];
        $inTable = false;
        $numbers = array_keys($lines);

        foreach ($numbers as $index => $number) {
            $line = $lines[$number];
            $next = $numbers[$index + 1] ?? null;
            $inTable = ($inTable && !$this->startsABlock($line) && !MarkdownHtmlBlock::startsAt($line)) || (null !== $next && $this->opensATable($line, $lines[$next]));
            $rows[$number] = $inTable;
        }

        return $rows;
    }

    // Because a line no pattern can read may open a table, a failed match counts as one.
    private function opensATable(string $header, string $delimiter): bool
    {
        if (!str_contains($delimiter, '|')) {
            return false;
        }

        // The list marker belongs to the item, not to the table, so both rows are read at the item's content column.
        $header = (string) preg_replace(MarkdownLineKinds::LIST_ITEM, '', $header, 1);
        $delimiter = ltrim($delimiter, " \t");

        $matches = preg_match(self::DELIMITER_ROW, $delimiter);
        $headerCells = $this->cellCount($header);
        $delimiterCells = $this->cellCount($delimiter);

        return (1 === $matches && $headerCells === $delimiterCells) || false === $matches || null === $headerCells || null === $delimiterCells;
    }

    private function cellCount(string $row): ?int
    {
        $inner = preg_replace(['/^[ \t]*\|/', '/(?<!\\\\)\|[ \t]*$/'], '', $row);
        $cells = null === $inner ? false : preg_split(self::CELL_EDGE, $inner);

        return false === $cells ? null : count($cells);
    }

    // Because a line the pattern cannot split may be a table row, it is read as one cell of its own.
    /**
     * @return list<string>
     */
    private function cellsOf(string $line): array
    {
        $cells = preg_split(self::CELL_EDGE, $line);

        return false === $cells ? [$line, ''] : $cells;
    }

    /**
     * @param list<string> $cells
     *
     * @return array{bool, bool, list<string>}
     */
    private function lineAfter(string $line, MarkdownHtmlBlock $html, array $cells): array
    {
        if ($html->holds($line)) {
            return [true, false, $this->readable($line, [$line], $html)];
        }

        [$ownLine, $cells] = $this->blockOf($line, $cells);

        return [false, $ownLine, $this->readable($line, $cells, $html->after($line))];
    }

    // Because an element block's backticks are text, they are taken out of its lines before code spans are read; a "|" in their place ends an address there without ending the run of characters a query value shares with it.
    /**
     * @param list<string> $cells
     *
     * @return list<string>
     */
    private function readable(string $line, array $cells, MarkdownHtmlBlock $block): array
    {
        return $block->isAnElementBlock() ? [str_replace('`', '|', $line)] : $cells;
    }

    // Because an HTML block, a table row and the lines GFM gives a block of their own each end a paragraph, a line is read as one of them first.
    /**
     * @param list<string> $cells
     *
     * @return array{bool, list<string>}
     */
    private function blockOf(string $line, array $cells): array
    {
        if (MarkdownHtmlBlock::startsAt($line)) {
            return [true, [$line]];
        }

        return [[$line] !== $cells || $this->isALineOfItsOwn($line), $cells];
    }

    // Because a line no pattern can read may be one of them, a failed match counts as a line of its own.
    private function isALineOfItsOwn(string $line): bool
    {
        return array_any(self::LINES_OF_THEIR_OWN, static fn (string $pattern): bool => 0 !== preg_match($pattern, $line));
    }

    // Because a line no pattern can read may start a block, a failed match counts as one, so it ends a table or a paragraph.
    private function startsABlock(string $line): bool
    {
        return '' === trim($line) || array_any(self::BLOCK_STARTS, static fn (string $pattern): bool => 0 !== preg_match($pattern, $line));
    }

    // Because GitHub reads each table cell alone, every cell after the first starts a paragraph of its own.
    /**
     * @param non-empty-list<array<int, string>> $paragraphs
     * @param list<string>                       $cells
     *
     * @return non-empty-list<array<int, string>>
     */
    private function withCells(array $paragraphs, int $number, array $cells): array
    {
        foreach ($cells as $index => $cell) {
            if (0 < $index) {
                $paragraphs[] = [];
            }

            $paragraphs[count($paragraphs) - 1][$number] = $cell;
        }

        return $paragraphs;
    }

    /**
     * @param array<int, string> $paragraph
     *
     * @return array<int, string>
     */
    private function withoutBlankLines(array $paragraph): array
    {
        return array_filter($paragraph, static fn (string $line): bool => '' !== trim($line));
    }
}
