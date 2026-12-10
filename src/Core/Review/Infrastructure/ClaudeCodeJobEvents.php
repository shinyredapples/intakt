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
        $results = $this->toolResults();

        return array_column($this->answeredReads($results), 1);
    }

    // Such a read whose one result the CLI itself describes as that file from its first line through its last, uncut, and whose text handed to the model holds those same lines, because a successful read may hold only a part (an offset, a limit, a page cut at the CLI's token cap) and several parts never prove that the reviewer saw them all; by path, with the text the model was given.
    /**
     * @return array<string, string>
     */
    public function completelyReadFiles(): array
    {
        $results = $this->toolResults();
        $whole = new ClaudeCodeWholeFileResults($results)->byCall();
        $complete = [];
        foreach ($this->answeredReads($results) as [$id, $file]) {
            $read = $whole[$id] ?? null;
            if (null !== $read && ReviewJob::CHECKOUT.'/'.$file === $read['path']) {
                $complete[$file] = $read['text'];
            }
        }

        return $complete;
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

    // Each tool result of the user events once, with what its event says of it, so every check of a result (its success, its uniqueness, its whole-file proof, the text the model was given) reads the same decoding; the CLI's own description counts only for an event that holds this result alone, because it writes one per event.
    /**
     * @return list<array{id: mixed, succeeded: bool, described: mixed, delivered: ?string}>
     */
    private function toolResults(): array
    {
        $results = [];
        foreach ($this->events as $event) {
            $message = 'user' === ($event[self::TYPE] ?? null) ? $event['message'] ?? null : null;
            $blocks = array_values(array_filter($this->contentOf($message), static fn (array $block): bool => 'tool_result' === ($block[self::TYPE] ?? null)));
            foreach ($blocks as $block) {
                $results[] = [
                    'id' => $block['tool_use_id'] ?? null,
                    'succeeded' => $this->succeeded($block),
                    'described' => 1 === count($blocks) ? $event['tool_use_result'] ?? null : null,
                    'delivered' => $this->deliveredBy($block),
                ];
            }
        }

        return $results;
    }

    // The text of the result as the model receives it: a string, or text blocks only, because an image or any other block is no text the lines of a file could be checked against.
    /**
     * @param array<mixed> $block
     */
    private function deliveredBy(array $block): ?string
    {
        $content = $block['content'] ?? null;
        if (is_string($content)) {
            return $content;
        }

        $texts = is_array($content) ? array_map(static fn (mixed $part): mixed => is_array($part) && 'text' === ($part[self::TYPE] ?? null) ? $part['text'] ?? null : null, $content) : [];

        return [] !== $texts && array_all($texts, static fn (mixed $text): bool => is_string($text)) ? implode('', $texts) : null;
    }

    /**
     * @param list<array{id: mixed, succeeded: bool, described: mixed, delivered: ?string}> $results
     *
     * @return list<array{string, string}>
     */
    private function answeredReads(array $results): array
    {
        $answered = array_column(array_filter($results, static fn (array $result): bool => $result['succeeded']), 'id');
        $reads = [];
        foreach ($this->assistantBlocks() as $block) {
            $file = $this->fileReadBy($block);
            $id = $block['id'] ?? null;
            if (null !== $file && is_string($id) && in_array($id, $answered, true)) {
                $reads[] = [$id, $file];
            }
        }

        return $reads;
    }

    /**
     * @return list<array<mixed>>
     */
    private function assistantBlocks(): array
    {
        $blocks = [];
        foreach ($this->events as $event) {
            $blocks = [...$blocks, ...$this->contentOf('assistant' === ($event[self::TYPE] ?? null) ? $event['message'] ?? null : null)];
        }

        return $blocks;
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

    /**
     * @param array<mixed> $block
     */
    private function succeeded(array $block): bool
    {
        // Only a missing or false error flag, because a flag of another type (null or the string "true") is no answer the CLI gives for a read that worked.
        return !array_key_exists('is_error', $block) || false === $block['is_error'];
    }

    // Under the mount point with no step up, no "." segment and nothing of git's own folder, because the CLI resolves a dotted path itself and could leave the checkout, and .git holds no file of the change; whether the head holds the path as a regular file is for ReviewJob's caller, which counts the read.
    private function inTheCheckout(string $path): bool
    {
        $segments = explode('/', substr($path, strlen(ReviewJob::CHECKOUT.'/')));

        return str_starts_with($path, ReviewJob::CHECKOUT.'/') && [] === array_intersect($segments, self::REFUSED_SEGMENTS);
    }
}
