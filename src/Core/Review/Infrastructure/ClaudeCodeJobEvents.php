<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\AI\Platform\Bridge\ClaudeCode\TokenUsageExtractor;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

// The stream-json events of the job's Claude Code, because only its own events, never the model's text, show what it read and spent.
final readonly class ClaudeCodeJobEvents
{
    private const string TYPE = 'type';

    // The only tool of the job's Claude Code that reads one file, because Grep and Glob can answer without opening a file of the checkout.
    private const string READ_TOOL = 'Read';

    private const array REFUSED_SEGMENTS = ['..', '.', '.git'];

    /**
     * @param list<array<mixed>> $events
     */
    public function __construct(
        private array $events,
    ) {
    }

    // The last result event, because the stream ends on it; refused when marked as an error, because such a result (a rate limit, a refused login) is the CLI's own text, never the reviewer's answer.
    public function answer(): ?string
    {
        $result = $this->lastResult();

        if (null === $result || false !== ($result['is_error'] ?? null)) {
            return null;
        }

        return is_string($result['result'] ?? null) ? $result['result'] : null;
    }

    // A Read call of a file of the checkout that the CLI answered without a tool error, because a call that failed or read elsewhere (git's own metadata included) showed the reviewer nothing of the change.
    /**
     * @return list<string>
     */
    public function readFiles(): array
    {
        $answered = array_map(static fn (array $block): mixed => $block['tool_use_id'] ?? null, array_filter($this->blocksOf('user'), $this->succeeded(...)));
        $files = [];
        foreach ($this->blocksOf('assistant') as $block) {
            $file = $this->fileReadBy($block);
            if (null !== $file && is_string($block['id'] ?? null) && in_array($block['id'], $answered, true)) {
                $files[] = $file;
            }
        }

        return $files;
    }

    // A Read call of a file of the checkout whose one successful result the CLI itself describes as that file from its first line through its last, uncut, because a successful read may hold only a part (an offset, a limit, a page cut at the CLI's token cap) and several parts never prove that the reviewer saw them all.
    /**
     * @return list<string>
     */
    public function completelyReadFiles(): array
    {
        $whole = $this->wholeFileResults();
        $files = [];
        foreach ($this->blocksOf('assistant') as $block) {
            $file = $this->fileReadBy($block);
            $id = $block['id'] ?? null;
            if (null !== $file && is_string($id) && ($whole[$id] ?? null) === ReviewJob::CHECKOUT.'/'.$file) {
                $files[] = $file;
            }
        }

        return $files;
    }

    // The usage of the final result, read by the same extractor as for the CLI in the app's own process, because that result covers every turn of the run; without one, or with one that counted nothing, the usage of each assistant message, because a CLI killed by its time or memory limit never writes its result and an error result may count nothing of what the messages spent.
    /**
     * @return list<TokenUsageInterface>
     */
    public function usage(): array
    {
        $result = $this->lastResult();
        $total = null === $result ? [] : $this->reportedIn($result);
        $messages = $this->messageUsage();
        $counted = array_any($total, static fn (TokenUsageInterface $usage): bool => 0 < (int) $usage->getPromptTokens() + (int) $usage->getCompletionTokens() + (int) $usage->getCachedTokens());

        return $counted || [] === $messages ? $total : $messages;
    }

    // The path each call's whole-file result names, by call id; only a call answered once, by a user event that holds its result alone, because the CLI writes `tool_use_result` once per event and could not say which of several results it describes.
    /**
     * @return array<array-key, string>
     */
    private function wholeFileResults(): array
    {
        $answers = [];
        $whole = [];
        foreach ($this->events as $event) {
            $results = array_values(array_filter($this->contentOf('user' === ($event[self::TYPE] ?? null) ? $event['message'] ?? null : null), static fn (array $block): bool => 'tool_result' === ($block[self::TYPE] ?? null)));
            foreach ($results as $result) {
                $answers[] = $result['tool_use_id'] ?? null;
            }
            $only = 1 === count($results) && $this->succeeded($results[0]) ? $results[0]['tool_use_id'] ?? null : null;
            $path = $this->wholeFileIn($event['tool_use_result'] ?? null);
            if (is_string($only) && null !== $path) {
                $whole[$only] = $path;
            }
        }
        $answers = array_count_values(array_filter($answers, is_string(...)));

        return array_filter($whole, static fn (int|string $id): bool => 1 === $answers[$id], ARRAY_FILTER_USE_KEY);
    }

    // The pinned CLI's own description of a text read (`startLine`, `numLines`, `totalLines`, `truncatedByTokenCap`), never the content shown to the model; anything missing or of another type proves nothing.
    private function wholeFileIn(mixed $result): ?string
    {
        $file = is_array($result) && 'text' === ($result[self::TYPE] ?? null) ? $result['file'] ?? null : null;

        if (!is_array($file) || !is_string($file['filePath'] ?? null) || !is_string($file['content'] ?? null) || 1 !== ($file['startLine'] ?? null)) {
            return null;
        }

        $uncut = !array_key_exists('truncatedByTokenCap', $file) || false === $file['truncatedByTokenCap'];

        return $uncut && is_int($file['numLines'] ?? null) && $file['numLines'] === ($file['totalLines'] ?? null) ? $file['filePath'] : null;
    }

    /**
     * @param array<mixed> $event
     *
     * @return list<TokenUsageInterface>
     */
    private function reportedIn(array $event): array
    {
        return ReportedUsage::in(new TokenUsageExtractor(), [$event]);
    }

    // Each message id once, and its last event with valid counts, because the CLI writes one event per content block of a message and repeats the message's usage on each.
    /**
     * @return list<TokenUsageInterface>
     */
    private function messageUsage(): array
    {
        $usage = [];
        foreach ($this->events as $event) {
            $message = 'assistant' === ($event[self::TYPE] ?? null) ? $event['message'] ?? null : null;
            if (is_array($message) && is_string($message['id'] ?? null)) {
                $usage[$message['id']] = array_last($this->reportedIn($message)) ?? $usage[$message['id']] ?? null;
            }
        }

        return array_values(array_filter($usage));
    }

    /**
     * @return array<mixed>|null
     */
    private function lastResult(): ?array
    {
        return array_last(array_filter($this->events, static fn (array $event): bool => 'result' === ($event[self::TYPE] ?? null)));
    }

    /**
     * @return list<array<mixed>>
     */
    private function blocksOf(string $type): array
    {
        $blocks = [];
        foreach ($this->events as $event) {
            $blocks = [...$blocks, ...$this->contentOf($type === ($event[self::TYPE] ?? null) ? $event['message'] ?? null : null)];
        }

        return $blocks;
    }

    /**
     * @param array<mixed> $block
     */
    private function succeeded(array $block): bool
    {
        // Only a missing or false error flag, because a flag of another type (null or the string "true") is no answer the CLI gives for a read that worked.
        return 'tool_result' === ($block[self::TYPE] ?? null) && (!array_key_exists('is_error', $block) || false === $block['is_error']);
    }

    /**
     * @param array<mixed> $block
     */
    private function fileReadBy(array $block): ?string
    {
        $input = 'tool_use' === ($block[self::TYPE] ?? null) && self::READ_TOOL === ($block['name'] ?? null) ? $block['input'] ?? null : null;
        $path = is_array($input) ? $input['file_path'] ?? null : null;

        return is_string($path) && $this->inTheCheckout($path) ? substr($path, strlen(ReviewJob::CHECKOUT.'/')) : null;
    }

    /**
     * @return list<array<mixed>>
     */
    private function contentOf(mixed $message): array
    {
        $content = is_array($message) ? $message['content'] ?? null : null;

        return is_array($content) ? array_values(array_filter($content, is_array(...))) : [];
    }

    // Under the mount point with no step up, no "." segment and nothing of git's own folder, because the CLI resolves a dotted path itself and could leave the checkout, and .git holds no file of the change; whether the head holds the path as a regular file is for ReviewJob's caller, which counts the read.
    private function inTheCheckout(string $path): bool
    {
        $segments = explode('/', substr($path, strlen(ReviewJob::CHECKOUT.'/')));

        return str_starts_with($path, ReviewJob::CHECKOUT.'/') && [] === array_intersect($segments, self::REFUSED_SEGMENTS);
    }
}
