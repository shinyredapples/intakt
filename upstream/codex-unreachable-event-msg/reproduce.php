<?php

declare(strict_types=1);

use Symfony\AI\Platform\Bridge\Codex\RawProcessResult;
use Symfony\Component\Process\Process;

// `codex exec --json` never prints a rollout-file line (see PROOF.md), so once the cleanup ships the bridge ignores one like any other unknown line.
$run = '{"type":"turn.started"}'.PHP_EOL
    .'{"type":"event_msg","timestamp":"2026-04-28T12:06:44.510Z","payload":{"type":"mcp_tool_call_end","call_id":"call-1","invocation":{"server":"files","tool":"read_file","arguments":{"path":"README.md"}}}}'.PHP_EOL
    .'{"type":"item.completed","item":{"id":"item_0","type":"agent_message","text":"The readme has a title."}}'.PHP_EOL
    .'{"type":"turn.completed","usage":{"input_tokens":900,"cached_input_tokens":0,"output_tokens":40}}'.PHP_EOL;

$process = new Process(['printf', '%s', $run]);
$process->start();

$toolCalls = new RawProcessResult($process)->getData()['tool_calls'] ?? [];
echo count($toolCalls), ' tool calls read from event_msg lines', PHP_EOL;

if ([] !== $toolCalls) {
    echo 'The bridge still parses event_msg lines, which codex exec --json never writes', PHP_EOL;

    exit(1);
}

echo 'REPRODUCTION PASSES', PHP_EOL;
