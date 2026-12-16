<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownProse
{
    private const array BLOCK_STARTS = [MarkdownLineKinds::HEADING, MarkdownLineKinds::LIST_ITEM, MarkdownLineKinds::THEMATIC_BREAK];

    // CommonMark: an HTML block that opens with "<!--" at the start of a line, also of a list item, runs to the line holding "-->".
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

    // Because a code block ends with the quote that holds it, each run of lines at one quote depth is read on its own;
    // inside an open fence a deeper quote marker is code, so it keeps the line in the run.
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
        $outsideCode = array_combine(array_keys($run), $this->codeBlocks->blanked(array_values($run)));
        $paragraphs = [[]];
        $previous = '';
        $inComment = false;

        foreach ($outsideCode as $number => $line) {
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

    private function opensACommentBlock(string $line): bool
    {
        return 1 === preg_match(self::COMMENT_BLOCK, $line, $opening) && !str_contains(substr($line, strlen($opening[0])), self::COMMENT_CLOSING);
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
