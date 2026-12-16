<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownProse
{
    private const array BLOCK_STARTS = [MarkdownLineKinds::HEADING, MarkdownLineKinds::LIST_ITEM, MarkdownLineKinds::THEMATIC_BREAK];

    // Because CommonMark runs an HTML block opened by "<!--" at the start of a line or list item to the line holding "-->", no blank line inside ends it.
    private const string COMMENT_BLOCK = '/^ {0,3}(?:(?:[-+*]|\d{1,9}[.)])[ \t]+)?<!--/';
    private const string COMMENT_CLOSING = '-->';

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

    // Because a code block ends with its quote, each run at one quote depth is read alone, and because a deeper ">" in an open fence is code, it stays in the run.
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

        foreach ($lines as $index => $line) {
            [$lineDepth, $content] = null !== $depth && null !== $position->fence ? $this->quotes->unquoted($line, $depth) : $this->quotes->unquoted($line);

            if ($lineDepth !== $depth) {
                $runs[] = [];
                $depth = $lineDepth;
                $position = $this->codeBlocks->start();
            }

            $position = $this->codeBlocks->after($content, $position);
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
        $inComment = false;

        foreach ($this->outsideCode($run) as $number => $line) {
            // Because a code span never reaches past its block, a blank line, a new block or the line after a heading ends the text it may span.
            if (!$inComment && ($this->startsABlock($line) || 1 === preg_match(MarkdownLineKinds::HEADING, $previous))) {
                $paragraphs[] = [];
            }

            $paragraphs[array_key_last($paragraphs)][$number] = $line;
            $previous = $line;
            $inComment = $inComment ? !str_contains($line, self::COMMENT_CLOSING) : $this->opensACommentBlock($line);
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
        $inComment = false;

        foreach ($run as $number => $line) {
            if (!$inComment) {
                $position = $this->codeBlocks->after($line, $position);
                $run[$number] = MarkdownLineKind::Code === $position->kind ? '' : $line;
            }

            $inComment = $inComment ? !str_contains($line, self::COMMENT_CLOSING) : $this->opensACommentBlock($run[$number]);
        }

        return $run;
    }

    private function startsABlock(string $line): bool
    {
        return '' === trim($line) || array_any(self::BLOCK_STARTS, static fn (string $pattern): bool => 1 === preg_match($pattern, $line));
    }

    private function opensACommentBlock(string $line): bool
    {
        return 1 === preg_match(self::COMMENT_BLOCK, $line, $opening) && !str_contains(substr($line, strlen($opening[0])), self::COMMENT_CLOSING);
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
