<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// The Read results the job's Claude Code itself describes as a whole file, uncut, and whose text handed to the model shows those same lines, because only its own `tool_use_result` says which lines a call returned, and only the result's content is what the model saw.
/**
 * @phpstan-import-type ToolResult from ClaudeCodeJobEvents
 */
final readonly class ClaudeCodeWholeFileResults
{
    private const string TYPE = 'type';

    /**
     * @param list<ToolResult> $results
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

    // Only when the delivered text holds the described content line by line, because the description is metadata beside what the model received; a line the CLI shortened no longer matches, so such a read is no whole read.
    /**
     * @return array{path: string, text: string}|null
     */
    private function wholeFileIn(mixed $described, mixed $delivered): ?array
    {
        $file = $this->describedWhole($described);
        $text = null === $file ? null : new ClaudeCodeShownLines($delivered)->text();

        return null !== $file && null !== $text && rtrim($text, "\n") === rtrim($file['content'], "\n") ? ['path' => $file['filePath'], 'text' => $text] : null;
    }

    // Only the pinned CLI's own fields of a text read (`startLine`, `numLines`, `totalLines`, `truncatedByTokenCap`), because anything missing or of another type is no answer it gives for a whole read.
    /**
     * @return array{filePath: string, content: string}|null
     */
    private function describedWhole(mixed $result): ?array
    {
        $file = is_array($result) && 'text' === ($result[self::TYPE] ?? null) ? $result['file'] ?? null : null;

        if (!is_array($file) || !is_string($file['filePath'] ?? null) || !is_string($file['content'] ?? null) || 1 !== ($file['startLine'] ?? null)) {
            return null;
        }

        $uncut = !array_key_exists('truncatedByTokenCap', $file) || false === $file['truncatedByTokenCap'];

        return $uncut && is_int($file['numLines'] ?? null) && $file['numLines'] >= 0 && $file['numLines'] === ($file['totalLines'] ?? null) ? ['filePath' => $file['filePath'], 'content' => $file['content']] : null;
    }
}
