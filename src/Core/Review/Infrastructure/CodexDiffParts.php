<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// The parts of a cut diff that the job's diff reader (docker/job/read-review-diff.mjs) answered Codex, from the CLI's own mcp_tool_call events, because the model's text could claim any read.
final readonly class CodexDiffParts
{
    // The server and tool docker/job/review.sh gives Codex, so no other tool's answer counts.
    public const string SERVER = 'intakt_diff';

    public const string TOOL = 'read_diff_part';

    // The reader's part size: Codex logs a tool's whole answer but hands the model at most the tool's output budget, which review.sh sets to 4,000 tokens (16,000 bytes as Codex counts them), so a larger part may have reached the model cut.
    public const int PART_BYTES = 8_000;

    private const string TYPE = 'type';

    private const string TEXT = 'text';

    /**
     * @param list<array<mixed>> $events
     */
    public function __construct(
        private array $events,
    ) {
    }

    // Null unless every part from the first to the last came back, each in one form, so a missing, failed, cut or doubtful part leaves the diff unread.
    public function wholeText(): ?string
    {
        $texts = [];
        $counts = [];
        foreach (array_filter(array_map($this->partIn(...), $this->events)) as [$part, $count, $text]) {
            if ($text !== ($texts[$part] ?? $text)) {
                return null;
            }
            $texts[$part] = $text;
            $counts[$count] = true;
        }

        return 1 === count($counts) ? $this->inOrder($texts, array_key_first($counts)) : null;
    }

    // Only a completed call of the reader's tool in the reader's own form (a label "Part <n> of <count>." and the part's text), because any other shape is not an answer the reader gave.
    /**
     * @param array<mixed> $event
     *
     * @return array{int, int, string}|null
     */
    private function partIn(array $event): ?array
    {
        $item = 'item.completed' === ($event[self::TYPE] ?? null) ? $event['item'] ?? null : null;
        $call = is_array($item) && 'mcp_tool_call' === ($item[self::TYPE] ?? null) && self::SERVER === ($item['server'] ?? null) && self::TOOL === ($item['tool'] ?? null);
        $content = $call && 'completed' === ($item['status'] ?? null) && null === ($item['error'] ?? null) && is_array($item['result'] ?? null) ? $item['result']['content'] ?? null : null;

        if (!is_array($content) || !array_is_list($content) || 2 !== count($content)) {
            return null;
        }

        return $this->labelled($this->textOf($content[0]), $this->textOf($content[1]));
    }

    // Exactly a type and a text in either order, because JSON members have no order and Codex may reserialize the reader's answer.
    private function textOf(mixed $block): ?string
    {
        $plain = is_array($block) && 2 === count($block) && array_key_exists(self::TYPE, $block) && array_key_exists(self::TEXT, $block) && self::TEXT === $block[self::TYPE];

        return $plain && is_string($block[self::TEXT]) ? $block[self::TEXT] : null;
    }

    /**
     * @return array{int, int, string}|null
     */
    private function labelled(?string $label, ?string $text): ?array
    {
        if (null === $label || null === $text || '' === $text || strlen($text) > self::PART_BYTES || 1 !== preg_match('/\APart ([1-9]\d{0,5}) of ([1-9]\d{0,5})\.\z/', $label, $numbers)) {
            return null;
        }
        [$part, $count] = [(int) $numbers[1], (int) $numbers[2]];

        return $part <= $count ? [$part, $count, $text] : null;
    }

    /**
     * @param array<int, string> $texts
     */
    private function inOrder(array $texts, int $count): ?string
    {
        ksort($texts);

        return array_keys($texts) === range(1, $count) ? implode('', $texts) : null;
    }
}
