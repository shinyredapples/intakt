<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// The Read results the job's Claude Code itself describes as a whole file, uncut, and whose text handed to the model shows those same lines, because only its own `tool_use_result` says which lines a call returned, and only the result's content is what the model saw.
final readonly class ClaudeCodeWholeFileResults
{
    private const string TYPE = 'type';

    // One line of the CLI's numbered Read output: the line number, padded with spaces, then a tab or an arrow, then the file's line.
    private const string NUMBERED_LINE = '/\A *(?<number>[0-9]+)(?:\t|→)(?<line>.*)\z/su';

    /**
     * @param list<array{id: mixed, succeeded: bool, described: mixed, delivered: ?string}> $results
     */
    public function __construct(
        private array $results,
    ) {
    }

    // The path each call's whole-file result names and the file's text the model was given, by call id; only for a call answered once, successfully, because a second result of the same call could say anything about what the model saw.
    /**
     * @return array<array-key, array{path: string, text: string}>
     */
    public function byCall(): array
    {
        $answersPerCall = array_count_values(array_filter(array_column($this->results, 'id'), is_string(...)));
        $whole = [];
        foreach ($this->results as $result) {
            $id = $result['id'];
            $read = $result['succeeded'] ? $this->wholeFileIn($result['described'], $result['delivered']) : null;
            if (is_string($id) && null !== $read && 1 === $answersPerCall[$id]) {
                $whole[$id] = $read;
            }
        }

        return $whole;
    }

    // Only the pinned CLI's own fields of a text read (`startLine`, `numLines`, `totalLines`, `truncatedByTokenCap`), because anything missing or of another type is no answer it gives for a whole read; and only when the delivered text holds the described content line by line, because the description is metadata beside what the model received.
    /**
     * @return array{path: string, text: string}|null
     */
    private function wholeFileIn(mixed $result, ?string $delivered): ?array
    {
        $file = is_array($result) && 'text' === ($result[self::TYPE] ?? null) ? $result['file'] ?? null : null;

        if (!is_array($file) || !is_string($file['filePath'] ?? null) || !is_string($file['content'] ?? null) || 1 !== ($file['startLine'] ?? null)) {
            return null;
        }

        $uncut = !array_key_exists('truncatedByTokenCap', $file) || false === $file['truncatedByTokenCap'];
        $counted = is_int($file['numLines'] ?? null) && $file['numLines'] >= 0 && $file['numLines'] === ($file['totalLines'] ?? null);
        $text = null === $delivered ? null : $this->linesShownIn($delivered);

        return $uncut && $counted && null !== $text && rtrim($text, "\n") === rtrim($file['content'], "\n") ? ['path' => $file['filePath'], 'text' => $text] : null;
    }

    // The file's lines from the numbered output, from line 1 up to the first line that is not the next numbered one, because the CLI may append its own note after the file; a line the CLI shortened no longer matches the content, so the read is no whole read.
    private function linesShownIn(string $delivered): string
    {
        $lines = [];
        foreach (explode("\n", $delivered) as $at => $line) {
            if (1 !== preg_match(self::NUMBERED_LINE, $line, $match) || (string) ($at + 1) !== $match['number']) {
                break;
            }
            $lines[] = $match['line'];
        }

        return implode("\n", $lines);
    }
}
