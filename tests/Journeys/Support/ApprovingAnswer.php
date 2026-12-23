<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

// A streamed Messages API answer, because the Anthropic platform streams a review, carrying an approval without findings, so the verdict step needs no model call.
final readonly class ApprovingAnswer
{
    private const string APPROVAL = '{"findings":[],"verdict":"approve","resolved":[],"follow_ups":[]}';

    /**
     * @return array{content_type: string, body: string}
     */
    public static function streamed(): array
    {
        $usage = ['input_tokens' => 10, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0];
        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg_journey', 'type' => 'message', 'role' => 'assistant', 'model' => 'journey-model', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => [...$usage, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => self::APPROVAL]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => [...$usage, 'output_tokens' => 20]],
            ['type' => 'message_stop'],
        ];
        $body = implode('', array_map(static fn (array $event): string => sprintf("event: %s\ndata: %s\n\n", $event['type'], json_encode($event, JSON_THROW_ON_ERROR)), $events));

        return ['content_type' => 'text/event-stream', 'body' => $body];
    }
}
