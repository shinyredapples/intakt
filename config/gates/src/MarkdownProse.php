<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownProse
{
    private const array BLOCK_STARTS = [MarkdownLineKinds::HEADING, MarkdownLineKinds::LIST_ITEM, MarkdownLineKinds::THEMATIC_BREAK];

    public function __construct(private MarkdownCodeBlocks $codeBlocks)
    {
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

    // Because a code block ends with the quote that holds it, each run of lines at one quote depth is read on its own.
    /**
     * @param list<string> $lines
     *
     * @return list<array<int, string>>
     */
    private function quoteRuns(array $lines): array
    {
        $runs = [];
        $depth = null;

        foreach ($lines as $index => $line) {
            [$lineDepth, $content] = $this->unquoted($line);

            if ($lineDepth !== $depth) {
                $runs[] = [];
                $depth = $lineDepth;
            }

            $runs[array_key_last($runs)][$index + 1] = $content;
        }

        return $runs;
    }

    /**
     * @return array{int, string}
     */
    private function unquoted(string $line): array
    {
        $depth = 0;

        while (1 === preg_match(MarkdownPage::QUOTE_MARKER, $line, $marker)) {
            $line = substr($line, strlen($marker[0]));
            ++$depth;
        }

        return [$depth, $line];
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

        foreach ($outsideCode as $number => $line) {
            // Because a code span never reaches past its block, a blank line, a new block or the line after a heading ends the text it may span.
            if ($this->startsABlock($line) || 1 === preg_match(MarkdownLineKinds::HEADING, $previous)) {
                $paragraphs[] = [];
            }

            $paragraphs[array_key_last($paragraphs)][$number] = $line;
            $previous = $line;
        }

        return array_values(array_filter(array_map($this->withoutBlankLines(...), $paragraphs)));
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
