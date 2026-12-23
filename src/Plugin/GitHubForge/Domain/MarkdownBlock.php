<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// The lines whose backticks can pair with each other, as written, because the blocks of a text joined again must give the text back byte for byte.
final readonly class MarkdownBlock
{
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
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $text, flags: PREG_SPLIT_NO_EMPTY);
        $lines = false === $lines ? throw TextNotRead::because(preg_last_error_msg()) : $lines;

        foreach ($lines as $index => $line) {
            $place = $place->after($line, $lines[$index + 1] ?? '');
            $block = 0 < $place->linesBefore ? array_pop($blocks) : null;
            $blocks[] = new self($place->kind, ($block->text ?? '').$line);
        }

        return $blocks;
    }
}
