<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// The lines whose backticks can pair with each other, as written, because the blocks of a text joined again must give the text back byte for byte.
final readonly class MarkdownBlock
{
    private const string CELL_EDGE = '/(?<!\\\\)(?=\|)/';

    private function __construct(
        public MarkdownLine $kind,
        public string $text,
    ) {
    }

    /**
     * @return list<self>
     */
    public static function allOf(string $text): array
    {
        $blocks = [];
        $place = MarkdownPlace::atTheStart();
        // CommonMark ends a line at a lone carriage return too (https://spec.commonmark.org/0.31.2/#line-ending).
        $lines = self::split('/(?<=\n)|(?<=\r)(?!\n)/', $text);

        foreach ($lines as $index => $line) {
            $place = $place->after($line, $lines[$index + 1] ?? '');
            $block = 0 < $place->linesBefore ? array_pop($blocks) : null;
            $blocks[] = new self($place->kind, ($block->text ?? '').$line);
        }

        return array_merge([], ...array_map(static fn (self $block): array => $block->cells(), $blocks));
    }

    // GitHub splits a table row into cells before it reads code spans, so a backtick never pairs across a "|" there.
    /**
     * @return list<self>
     */
    private function cells(): array
    {
        return MarkdownLine::Row === $this->kind ? array_map(static fn (string $cell): self => new self(MarkdownLine::Row, $cell), self::split(self::CELL_EDGE, $this->text)) : [$this];
    }

    /**
     * @return list<string>
     */
    private static function split(string $edge, string $text): array
    {
        $parts = preg_split($edge, $text, flags: PREG_SPLIT_NO_EMPTY);

        return false === $parts ? throw TextNotRead::because(preg_last_error_msg()) : $parts;
    }
}
