<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownProse
{
    private const array BLOCK_STARTS = [MarkdownLineKinds::HEADING, MarkdownLineKinds::LIST_ITEM, MarkdownLineKinds::THEMATIC_BREAK];

    // Because GFM ends inline content at a heading, a setext underline, a thematic break and an HTML block start, a code span never reaches into or out of such a line.
    private const array LINES_OF_THEIR_OWN = [MarkdownLineKinds::HEADING, MarkdownLineKinds::THEMATIC_BREAK, '/^ {0,3}(?:=+|-+)[ \t]*$/', '/^ {0,3}<[A-Za-z\/!?]/'];

    // Because GitHub splits a table row into cells before it reads code spans, a line with an unescaped "|" is read cell by cell.
    private const string CELL_EDGE = '/(?<!\\\\)\|/';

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

        foreach ($this->quoteRuns(explode("\n", $text)) as $run) {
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
        $comment = MarkdownCommentBlock::Outside;

        foreach ($lines as $index => $line) {
            $verbatim = null !== $depth && (MarkdownCommentBlock::Open === $comment || null !== $position->fence);
            [$lineDepth, $content] = $verbatim ? $this->quotes->unquoted($line, $depth) : $this->quotes->unquoted($line);

            if ($lineDepth !== $depth) {
                $runs[] = [];
                $depth = $lineDepth;
                $position = $this->codeBlocks->start();
                $comment = MarkdownCommentBlock::Outside;
            }

            [$position, $comment] = $this->codeAndCommentAfter($content, $position, $comment);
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
        $comment = MarkdownCommentBlock::Outside;
        $afterOwnLine = false;

        foreach ($this->outsideCode($run) as $number => $line) {
            $inComment = MarkdownCommentBlock::Open === $comment;
            [$ownLine, $cells] = $inComment ? [false, [$line]] : $this->blockOf($line);

            // Because a code span never reaches past its block, a blank line, a new block, a line of its own or the line after one ends the text it may span.
            if (!$inComment && ($ownLine || $afterOwnLine || $this->startsABlock($line))) {
                $paragraphs[] = [];
            }

            $paragraphs = $this->withCells($paragraphs, $number, $cells);
            $afterOwnLine = $inComment || $ownLine;
            $comment = $comment->after($line);
        }

        return array_values(array_filter(array_map($this->withoutBlankLines(...), $paragraphs)));
    }

    // Because a comment block's lines are HTML, a fence marker inside it opens no code block, so code is only read outside comment blocks.
    /**
     * @param array<int, string> $run
     *
     * @return array<int, string>
     */
    private function outsideCode(array $run): array
    {
        $position = $this->codeBlocks->start();
        $comment = MarkdownCommentBlock::Outside;

        foreach ($run as $number => $line) {
            $inComment = MarkdownCommentBlock::Open === $comment;
            [$position, $comment] = $this->codeAndCommentAfter($line, $position, $comment);
            $run[$number] = !$inComment && MarkdownLineKind::Code === $position->kind ? '' : $line;
        }

        return $run;
    }

    // Because a fence marker inside a comment block is HTML and a comment opening inside code is code, every pass reads both through this one step.
    /**
     * @return array{MarkdownFencePosition, MarkdownCommentBlock}
     */
    private function codeAndCommentAfter(string $line, MarkdownFencePosition $position, MarkdownCommentBlock $comment): array
    {
        if (MarkdownCommentBlock::Open === $comment) {
            return [$position, $comment->after($line)];
        }

        $position = $this->codeBlocks->after($line, $position);

        return [$position, MarkdownLineKind::Code === $position->kind ? $comment : $comment->after($line)];
    }

    // Because a comment block, a table row and the lines GFM gives a block of their own each end a paragraph, a line is read as one of them first.
    /**
     * @return array{bool, list<string>}
     */
    private function blockOf(string $line): array
    {
        if (MarkdownCommentBlock::startsAt($line)) {
            return [true, [$line]];
        }

        $cells = $this->cellsOf($line);

        return [[$line] !== $cells || $this->isALineOfItsOwn($line), $cells];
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

    // Because a line no pattern can read may be one of them, a failed match counts as a line of its own.
    private function isALineOfItsOwn(string $line): bool
    {
        return array_any(self::LINES_OF_THEIR_OWN, static fn (string $pattern): bool => 0 !== preg_match($pattern, $line));
    }

    private function startsABlock(string $line): bool
    {
        return '' === trim($line) || array_any(self::BLOCK_STARTS, static fn (string $pattern): bool => 1 === preg_match($pattern, $line));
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
