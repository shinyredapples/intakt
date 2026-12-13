<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Closure;
use Intakt\Core\Ai\Contract\Provider;
use SensitiveParameter;
use Symfony\AI\Platform\Bridge\Codex\TokenUsageExtractor;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Untrusted, because the reviewer wrote it: only its shape is checked here, and the verdict in it is checked by whoever reads it.
#[Exclude]
final readonly class ReviewJobAnswer
{
    private const string TYPE = 'type';

    // Exactly the whitespace JSON allows inside a line, because trim() on its own also drops NUL and the vertical tab, and a line of those is no line of the CLI's.
    private const string BLANK = " \t\r";

    // Fixed, because docker/job/review.sh gives the diff reader these names and only a call of that server's tool proves a read.
    private const string DIFF_SERVER = 'intakt_diff';

    private const string DIFF_TOOL = 'read_diff';

    private const string DIGEST = 'sha256';

    /**
     * @param list<string>              $readFiles
     * @param list<string>              $completelyReadFiles
     * @param list<TokenUsageInterface> $usage
     * @param list<string>              $diffReads
     */
    private function __construct(
        public string $text,
        // The checkout's paths the CLI's own events show as read, never the model's text; whether the head holds them as regular files is checked against the head, because a read follows a committed link.
        public array $readFiles,
        // Those of the reads whose own result shows the whole file, uncut, in one call, because a successful read alone may show only a part.
        public array $completelyReadFiles,
        // What the CLI reported it spent; empty when it reported nothing, so the vendor leaves the call unsettled instead of settling it as zero.
        public array $usage,
        // Digests of the texts the diff reader returned, one per successful call logged before the answering message, so the raw text, which may hold a login, is not kept.
        private array $diffReads = [],
    ) {
    }

    /**
     * @param Closure(string): string $redacted
     *
     * @throws ReviewJobFailure|UnreadableJobAnswer
     */
    public static function read(Provider $provider, #[SensitiveParameter] string $output, #[SensitiveParameter] Closure $redacted): self
    {
        $raw = self::events($output) ?? [];
        $events = self::redacted($raw, $redacted);
        $claudeCode = new ClaudeCodeJobEvents($events);
        $codex = Provider::Codex === $provider ? self::codexAnswer($events, $raw) : null;
        $text = match ($provider) {
            Provider::ClaudeCode => $claudeCode->answer(),
            Provider::Codex => $codex[0] ?? null,
            default => null,
        };

        // Read apart, because a last line cut off mid-write refuses the answer and spends what the events before it report.
        $usage = self::usageIn($provider, $output, $redacted);

        if (null === $text || '' === $text) {
            throw new UnreadableJobAnswer($provider, $usage);
        }

        // No read of the checkout counts for Codex, because the job's Codex has its shell and every file tool off; its one read is the diff reader's, taken before redaction, because a redacted copy is no longer the file Intakt placed.
        if (Provider::ClaudeCode !== $provider) {
            return new self($text, [], [], $usage, $codex[1] ?? []);
        }

        return new self($text, $claudeCode->readFiles(), $claudeCode->completelyReadFiles(), $usage);
    }

    // Byte for byte, because a read the log shows cut short, split or changed is no proof that the reviewer saw the whole diff.
    public function showsAWholeDiffRead(#[SensitiveParameter] string $wholeDiff): bool
    {
        return in_array(hash(self::DIGEST, $wholeDiff), $this->diffReads, true);
    }

    // Apart from read(), because a CLI that failed reports what it spent and answers nothing; its last line may be cut off, because a CLI killed by its time or memory limit stops mid-write, and every line before it must still be an event.
    /**
     * @param Closure(string): string $redacted
     *
     * @return list<TokenUsageInterface>
     */
    public static function usageIn(Provider $provider, #[SensitiveParameter] string $output, #[SensitiveParameter] Closure $redacted): array
    {
        return self::usageOf($provider, self::redacted(self::events(self::withoutCutLastLine($output)) ?? [], $redacted));
    }

    // Read the way CompletedCodexTurn reads them in the app's own process: only from the CLI's own error and turn.failed events, never from an agent message, so a reviewer's text cannot take an account out; a line that is no event is skipped, so a diagnostic hides no error; and none once a turn completed with its usage, because the CLI got over an error before that.
    /**
     * @param Closure(string): string $redacted
     *
     * @return list<string>
     */
    public static function codexErrorsIn(#[SensitiveParameter] string $output, #[SensitiveParameter] Closure $redacted): array
    {
        $lines = self::linesOf($output);
        $events = self::redacted(array_values(array_filter(array_map(self::eventOf(...), $lines), is_array(...))), $redacted);

        if ([] !== array_filter($events, static fn (array $event): bool => 'turn.completed' === ($event[self::TYPE] ?? null) && is_array($event['usage'] ?? null))) {
            return [];
        }

        return array_values(array_filter(array_map(self::codexErrorOf(...), $events), is_string(...)));
    }

    /**
     * @return list<array<mixed>>|null
     */
    // Every line must be an event, so output that is not the CLI's event stream is never searched for an answer, a read or usage.
    private static function events(#[SensitiveParameter] string $output): ?array
    {
        $events = [];

        foreach (self::linesOf($output) as $line) {
            $event = self::eventOf($line);
            if (null === $event) {
                return null;
            }
            $events[] = $event;
        }

        return $events;
    }

    // Only what follows the last line end, because a line with its line end was written whole, and one that is no event shows that the output is not the CLI's event stream.
    private static function withoutCutLastLine(#[SensitiveParameter] string $output): string
    {
        $lines = explode("\n", $output);
        $last = array_pop($lines);

        return '' === trim($last, self::BLANK) || null !== self::eventOf($last) ? $output : implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private static function linesOf(#[SensitiveParameter] string $output): array
    {
        return array_values(array_filter(explode("\n", $output), static fn (string $line): bool => '' !== trim($line, self::BLANK)));
    }

    /**
     * @return array<mixed>|null
     */
    private static function eventOf(#[SensitiveParameter] string $line): ?array
    {
        $event = json_decode($line, true);

        $type = is_array($event) ? $event['type'] ?? null : null;

        return is_array($event) && is_string($type) && '' !== $type ? $event : null;
    }

    // After decoding, because JSON may escape any character of a value, and before anything else reads the events.
    /**
     * @param list<array<mixed>>      $events
     * @param Closure(string): string $redacted
     *
     * @return list<array<mixed>>
     */
    private static function redacted(#[SensitiveParameter] array $events, #[SensitiveParameter] Closure $redacted): array
    {
        array_walk_recursive($events, static function (#[SensitiveParameter] mixed &$value) use ($redacted): void {
            $value = is_string($value) ? $redacted($value) : $value;
        });

        return $events;
    }

    // The last message answers only once its own turn completed, because a turn that failed or was cut off may end on a message the reviewer had not finished, and a later turn's turn.completed says nothing about it.
    // With it, the diff reads logged before that message alone, because a read after the verdict was written cannot have informed it.
    /**
     * @param list<array<mixed>> $events
     * @param list<array<mixed>> $raw    the same events before redaction
     *
     * @return array{string, list<string>}|null
     */
    private static function codexAnswer(array $events, #[SensitiveParameter] array $raw): ?array
    {
        $answer = null;
        $pending = null;
        $reads = [];

        foreach ($events as $index => $event) {
            $read = self::diffReadOf($raw[$index] ?? []);
            if (null !== $read) {
                $reads[] = $read;
                continue;
            }

            $message = self::agentMessageOf($event);
            if (null !== $message) {
                [$answer, $pending] = [null, [$message, $reads]];
                continue;
            }

            match ($event[self::TYPE] ?? null) {
                'turn.completed' => [$answer, $pending] = [$pending ?? $answer, null],
                'turn.started', 'turn.failed' => $pending = null,
                default => null,
            };
        }

        return $answer;
    }

    /**
     * @param list<array<mixed>> $events
     *
     * @return list<TokenUsageInterface>
     */
    private static function usageOf(Provider $provider, array $events): array
    {
        return match ($provider) {
            Provider::ClaudeCode => new ClaudeCodeJobEvents($events)->usage(),
            Provider::Codex => self::codexUsage($events),
            default => [],
        };
    }

    // Each completed turn reports its own usage, so every one is kept.
    /**
     * @param list<array<mixed>> $events
     *
     * @return list<TokenUsageInterface>
     */
    private static function codexUsage(array $events): array
    {
        return ReportedUsage::in(new TokenUsageExtractor(), array_filter($events, static fn (array $event): bool => 'turn.completed' === ($event[self::TYPE] ?? null)));
    }

    /**
     * @param array<mixed> $event
     */
    private static function agentMessageOf(array $event): ?string
    {
        $item = self::completedItemOf($event, 'agent_message');

        return is_string($item['text'] ?? null) ? $item['text'] : null;
    }

    /**
     * @param array<mixed> $event
     *
     * @return array<mixed>|null
     */
    private static function completedItemOf(array $event, string $type): ?array
    {
        $item = 'item.completed' === ($event[self::TYPE] ?? null) ? $event['item'] ?? null : null;

        return is_array($item) && $type === ($item[self::TYPE] ?? null) ? $item : null;
    }

    // Only a completed call of the reader's one tool, without an error, in the result or beside it, and with one text block, because a started, failed or split call shows no whole read in one call.
    /**
     * @param array<mixed> $event
     */
    private static function diffReadOf(#[SensitiveParameter] array $event): ?string
    {
        $call = self::completedItemOf($event, 'mcp_tool_call');
        $isTheReader = null !== $call && self::DIFF_SERVER === ($call['server'] ?? null) && self::DIFF_TOOL === ($call['tool'] ?? null);
        if (!$isTheReader || 'completed' !== ($call['status'] ?? null) || null !== ($call['error'] ?? null)) {
            return null;
        }
        $result = is_array($call['result'] ?? null) ? $call['result'] : [];
        if (in_array(true, [$result['isError'] ?? null, $result['is_error'] ?? null], true)) {
            return null;
        }
        $content = $result['content'] ?? null;
        $block = is_array($content) && array_is_list($content) && 1 === count($content) ? $content[0] : null;

        return is_array($block) && 'text' === ($block[self::TYPE] ?? null) && is_string($block['text'] ?? null) ? hash(self::DIGEST, $block['text']) : null;
    }

    /**
     * @param array<mixed> $event
     */
    private static function codexErrorOf(array $event): ?string
    {
        $message = match ($event[self::TYPE] ?? null) {
            'error' => $event['message'] ?? null,
            'turn.failed' => is_array($event['error'] ?? null) ? $event['error']['message'] ?? null : null,
            default => null,
        };

        return is_string($message) ? $message : null;
    }
}
