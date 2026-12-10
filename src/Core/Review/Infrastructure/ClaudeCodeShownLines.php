<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// The file's lines in the text of a Read result as the model received it, because the CLI's `tool_use_result` beside it is only metadata and proves nothing about what the model saw.
final readonly class ClaudeCodeShownLines
{
    private const string TYPE = 'type';

    // Spaces, the line number, then a tab or an arrow, because the pinned CLI numbers each line of a Read result so; anything else ends the file's lines.
    private const string NUMBERED_LINE = '/\A *(?<number>[0-9]+)(?:\t|→)(?<line>.*)\z/su';

    public function __construct(
        private mixed $content,
    ) {
    }

    // From line 1 up to the first line that is not the next numbered one, because the CLI may append its own note after the file; null for content that is no text, such as an image block.
    public function text(): ?string
    {
        $delivered = $this->delivered();
        if (null === $delivered) {
            return null;
        }

        $lines = [];
        foreach (explode("\n", $delivered) as $at => $line) {
            if (1 !== preg_match(self::NUMBERED_LINE, $line, $match) || (string) ($at + 1) !== $match['number']) {
                break;
            }
            $lines[] = $match['line'];
        }

        return implode("\n", $lines);
    }

    // A string, or text blocks only, because any other block is no text the file's lines could be read from.
    private function delivered(): ?string
    {
        if (is_string($this->content)) {
            return $this->content;
        }

        $blocks = is_array($this->content) ? $this->content : [];
        $texts = array_filter(array_map($this->textOf(...), $blocks), is_string(...));

        return [] !== $blocks && count($texts) === count($blocks) ? implode('', $texts) : null;
    }

    private function textOf(mixed $block): ?string
    {
        $text = is_array($block) && 'text' === ($block[self::TYPE] ?? null) ? $block['text'] ?? null : null;

        return is_string($text) ? $text : null;
    }
}
