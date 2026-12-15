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
        $paragraphs = [];
        $current = [];

        foreach ($outsideCode as $number => $line) {
            // Because a code span never reaches past its block, a blank line or a new block ends the text it may span.
            if ('' === trim($line) || $this->startsABlock($line)) {
                $paragraphs = [] === $current ? $paragraphs : [...$paragraphs, $current];
                $current = [];
            }

            if ('' !== trim($line)) {
                $current[$number] = $line;
            }
        }

        return [] === $current ? $paragraphs : [...$paragraphs, $current];
    }

    private function startsABlock(string $line): bool
    {
        return array_any(self::BLOCK_STARTS, static fn (string $pattern): bool => 1 === preg_match($pattern, $line));
    }
}
