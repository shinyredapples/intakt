<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// The Read results the job's Claude Code itself describes as a whole file, uncut, because only its own `tool_use_result` says which lines a call returned; the content shown to the model never does.
final readonly class ClaudeCodeWholeFileResults
{
    private const string TYPE = 'type';

    /**
     * @param list<array<mixed>> $events
     */
    public function __construct(
        private array $events,
    ) {
    }

    // The path each call's whole-file result names, by call id; only for a call answered once, by a user event that holds its result alone, because the CLI writes one `tool_use_result` per event and could not say which of several results it describes.
    /**
     * @return array<array-key, string>
     */
    public function byCall(): array
    {
        $results = array_map($this->resultsIn(...), $this->events);
        $answersPerCall = $this->countAnswersPerCall($results);
        $whole = [];
        foreach ($this->events as $index => $event) {
            $id = 1 === count($results[$index]) ? $results[$index][0]['tool_use_id'] ?? null : null;
            $path = $this->wholeFileIn($event['tool_use_result'] ?? null);
            if (is_string($id) && null !== $path && 1 === $answersPerCall[$id]) {
                $whole[$id] = $path;
            }
        }

        return $whole;
    }

    /**
     * @param list<list<array<mixed>>> $results the tool results of each event
     *
     * @return array<array-key, int>
     */
    private function countAnswersPerCall(array $results): array
    {
        $ids = array_column(array_merge([], ...$results), 'tool_use_id');

        return array_count_values(array_filter($ids, is_string(...)));
    }

    /**
     * @param array<mixed> $event
     *
     * @return list<array<mixed>>
     */
    private function resultsIn(array $event): array
    {
        $message = 'user' === ($event[self::TYPE] ?? null) ? $event['message'] ?? null : null;
        $content = is_array($message) ? $message['content'] ?? null : null;

        return is_array($content) ? array_values(array_filter($content, static fn (mixed $block): bool => is_array($block) && 'tool_result' === ($block[self::TYPE] ?? null))) : [];
    }

    // Only the pinned CLI's own fields of a text read (`startLine`, `numLines`, `totalLines`, `truncatedByTokenCap`), because anything missing or of another type is no answer it gives for a whole read.
    private function wholeFileIn(mixed $result): ?string
    {
        $file = is_array($result) && 'text' === ($result[self::TYPE] ?? null) ? $result['file'] ?? null : null;

        if (!is_array($file) || !is_string($file['filePath'] ?? null) || !is_string($file['content'] ?? null) || 1 !== ($file['startLine'] ?? null)) {
            return null;
        }

        $uncut = !array_key_exists('truncatedByTokenCap', $file) || false === $file['truncatedByTokenCap'];

        return $uncut && is_int($file['numLines'] ?? null) && $file['numLines'] >= 0 && $file['numLines'] ===($file['totalLines'] ?? null) ? $file['filePath'] : null;
    }
}
