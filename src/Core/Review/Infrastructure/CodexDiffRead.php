<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Read from the CLI's own event before redaction, because a redacted copy is no longer the file Intakt placed; only a digest leaves, because the raw text may hold a login.
#[Exclude]
final readonly class CodexDiffRead
{
    public const string DIGEST = 'sha256';

    // Fixed, because docker/job/review.sh gives the diff reader these names and only a call of that server's tool proves a read.
    private const string SERVER = 'intakt_diff';

    private const string TOOL = 'read_diff';

    private const string TYPE = 'type';

    // Only a completed call of the reader's one tool, without an error in the result or beside it, and with one text block, because a started, failed or split call shows no whole read in one call.
    /**
     * @param array<mixed> $event
     */
    public static function digestOf(#[SensitiveParameter] array $event): ?string
    {
        $result = self::resultOf($event);
        $failed = null === $result || in_array(true, [$result['isError'] ?? null, $result['is_error'] ?? null], true);
        $content = $failed ? null : $result['content'] ?? null;
        $block = is_array($content) && array_is_list($content) && 1 === count($content) ? $content[0] : null;

        return is_array($block) && 'text' === ($block[self::TYPE] ?? null) && is_string($block['text'] ?? null) ? hash(self::DIGEST, $block['text']) : null;
    }

    /**
     * @param array<mixed> $event
     *
     * @return array<mixed>|null
     */
    private static function resultOf(#[SensitiveParameter] array $event): ?array
    {
        $call = 'item.completed' === ($event[self::TYPE] ?? null) ? $event['item'] ?? null : null;
        $isTheReader = is_array($call) && 'mcp_tool_call' === ($call[self::TYPE] ?? null) && self::SERVER === ($call['server'] ?? null) && self::TOOL === ($call['tool'] ?? null);
        if (!$isTheReader || 'completed' !== ($call['status'] ?? null) || null !== ($call['error'] ?? null)) {
            return null;
        }

        return is_array($call['result'] ?? null) ? $call['result'] : null;
    }
}
