<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// The Read results the job's Claude Code itself describes as a whole file, uncut, because only its own `tool_use_result` says which lines a call returned; the content shown to the model never does.
final readonly class ClaudeCodeWholeFileResults
{
    private const string TYPE = 'type';

    /**
     * @param list<array{id: mixed, succeeded: bool, described: mixed}> $results
     */
    public function __construct(
        private array $results,
    ) {
    }

    // The path each call's whole-file result names, by call id; only for a call answered once, successfully, because a second result of the same call could say anything about what the model saw.
    /**
     * @return array<array-key, string>
     */
    public function byCall(): array
    {
        $answersPerCall = array_count_values(array_filter(array_column($this->results, 'id'), is_string(...)));
        $whole = [];
        foreach ($this->results as $result) {
            $id = $result['id'];
            $path = $result['succeeded'] ? $this->wholeFileIn($result['described']) : null;
            if (is_string($id) && null !== $path && 1 === $answersPerCall[$id]) {
                $whole[$id] = $path;
            }
        }

        return $whole;
    }

    // Only the pinned CLI's own fields of a text read (`startLine`, `numLines`, `totalLines`, `truncatedByTokenCap`), because anything missing or of another type is no answer it gives for a whole read.
    private function wholeFileIn(mixed $result): ?string
    {
        $file = is_array($result) && 'text' === ($result[self::TYPE] ?? null) ? $result['file'] ?? null : null;

        if (!is_array($file) || !is_string($file['filePath'] ?? null) || !is_string($file['content'] ?? null) || 1 !== ($file['startLine'] ?? null)) {
            return null;
        }

        $uncut = !array_key_exists('truncatedByTokenCap', $file) || false === $file['truncatedByTokenCap'];

        return $uncut && is_int($file['numLines'] ?? null) && $file['numLines'] >= 0 && $file['numLines'] === ($file['totalLines'] ?? null) ? $file['filePath'] : null;
    }
}
