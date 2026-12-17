<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownProse
{
    private const array BLOCK_STARTS = [MarkdownLineKinds::HEADING, MarkdownLineKinds::LIST_ITEM, MarkdownLineKinds::THEMATIC_BREAK];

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
        $previous = '';
        $comment = MarkdownCommentBlock::Outside;
        $afterComment = false;

        foreach ($this->outsideCode($run) as $number => $line) {
            $inComment = MarkdownCommentBlock::Open === $comment;
            $startsAComment = !$inComment && MarkdownCommentBlock::startsAt($line);

            // Because a code span never reaches past its block, a blank line, a new block, a comment block or the line after a heading or a comment block ends the text it may span.
            if (!$inComment && ($startsAComment || $afterComment || $this->startsABlock($line) || 1 === preg_match(MarkdownLineKinds::HEADING, $previous))) {
                $paragraphs[] = [];
            }

            $paragraphs[array_key_last($paragraphs)][$number] = $line;
            $previous = $line;
            $afterComment = $inComment || $startsAComment;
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

    private function startsABlock(string $line): bool
    {
        return '' === trim($line) || array_any(self::BLOCK_STARTS, static fn (string $pattern): bool => 1 === preg_match($pattern, $line));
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
