Commit:

```
[Platform][Codex] Remove unreachable event_msg tool call parsing

RawProcessResult read tool calls from event_msg lines with an
mcp_tool_call_start or mcp_tool_call_end payload, but the event stream
of codex exec --json never contains such lines: its events are
ThreadEvent lines (thread.*, turn.*, item.* and error). The only stdout
output that can look like one is model-written text on an opt-in path
(the final message with -o /dev/stdout), which the removed branch
misread as a tool call. The event_msg line is the format
of the session rollout files Codex writes to disk, and its MCP events
are mcp_tool_call_begin and mcp_tool_call_end; mcp_tool_call_start
never existed. MCP tool calls keep arriving as mcp_tool_call items in
item.started and item.completed events, which the bridge still reads.
```

---

[Platform][Codex] Remove unreachable event_msg tool call parsing

| Q             | A
| ------------- | ---
| Bug fix?      | no
| New feature?  | no
| Docs?         | no
| Issues        | -
| License       | MIT

Follow-up to the review thread on `Codex/RawProcessResult.php` in #2875. `RawProcessResult::extractToolCalls()` has a second branch for lines like `{"type":"event_msg","payload":{"type":"mcp_tool_call_end",...}}`, added in #2015. The bridge reads the stdout of `codex exec --json`, and the CLI's own event stream there never contains such a line:

- `--json` selects `EventProcessorWithJsonOutput` ([lib.rs](https://github.com/openai/codex/blob/021fccb046508938c4754982efccfb51d6e8356e/codex-rs/exec/src/lib.rs#L898-L904)); the crate denies `clippy::print_stdout` and states that in `--json` mode stdout must be JSONL ([lib.rs](https://github.com/openai/codex/blob/021fccb046508938c4754982efccfb51d6e8356e/codex-rs/exec/src/lib.rs#L1-L6)), and logs go to stderr ([lib.rs](https://github.com/openai/codex/blob/021fccb046508938c4754982efccfb51d6e8356e/codex-rs/exec/src/lib.rs#L347-L350)). The only exemption that runs in JSON mode is `EventProcessorWithJsonOutput::emit(ThreadEvent)` ([event_processor_with_jsonl_output.rs](https://github.com/openai/codex/blob/021fccb046508938c4754982efccfb51d6e8356e/codex-rs/exec/src/event_processor_with_jsonl_output.rs#L105-L117)). Beyond that, the code `codex exec` runs (its own crate and the crates it depends on) writes to stdout only on opt-in paths and only plain text (the final message with `-o /dev/stdout`, an LM Studio model download with `--oss`, an MCP OAuth URL when installing a skill's MCP server), so the CLI's own event stream never contains an `event_msg` line; the only stdout output that can look like one is model-written text on such an opt-in path. `ThreadEvent` has the types `thread.started`, `turn.started`, `turn.completed`, `turn.failed`, `item.started`, `item.updated`, `item.completed` and `error` ([exec_events.rs](https://github.com/openai/codex/blob/021fccb046508938c4754982efccfb51d6e8356e/codex-rs/exec/src/exec_events.rs#L10-L37)). This format came with openai/codex#4177 and replaced the old `--json` output in openai/codex#4525 (Codex CLI 0.43.0).
- Before that, `--json` printed protocol events as `{"id": ..., "msg": {"type": ...}}`, without a top-level `type` ([event_processor_with_json_output.rs](https://github.com/openai/codex/blob/a0c37f5d07163de86a4ee1c6f9962d059b14a722/codex-rs/exec/src/event_processor_with_json_output.rs#L55-L58), [`Event`](https://github.com/openai/codex/blob/a0c37f5d07163de86a4ee1c6f9962d059b14a722/codex-rs/protocol/src/protocol.rs#L412-L417)). So no version of `codex exec --json` wrote `event_msg`.
- `{"type":"event_msg","payload":...}` is a line of the session rollout files Codex writes to disk: `RolloutItem::EventMsg`, serialized with a `type` tag and a `payload` field ([rollout_payload.rs](https://github.com/openai/codex/blob/021fccb046508938c4754982efccfb51d6e8356e/codex-rs/history/src/rollout_payload.rs#L31-L71)).
- The MCP events in that format are `mcp_tool_call_begin` and `mcp_tool_call_end` ([protocol.rs](https://github.com/openai/codex/blob/021fccb046508938c4754982efccfb51d6e8356e/codex-rs/protocol/src/protocol.rs#L1636-L1640)). No commit of openai/codex has an event named `mcp_tool_call_start`, which the branch uses to pair a start with its end; the text occurs only inside function names such as `notify_mcp_tool_call_started`.

The recorded run in `Tests/Fixtures/mcp_tool_call.jsonl` (Codex CLI 0.166.0, one MCP tool call) has only `ThreadEvent` lines, and its call arrives as an `mcp_tool_call` item in `item.started` and `item.completed`, which the bridge keeps reading.

The change removes the private `extractEventMessageToolCall()`, its `match` arm and the `mcp_tool_call_start` condition, and the test `testGetDataCollectsEventMessageMcpToolCalls`, which fed the bridge a hand-written `event_msg` line. No public API changes, and the CLI's own event stream is read as before. One side effect: with `-o /dev/stdout`, a final message that the model writes as an `event_msg`-shaped JSON line is read by the current branch as a tool call, and after this change it is ignored like any other unknown line.

Tests: the Codex bridge suite passes (74 tests; 75 before, the removed test is the difference), PHPStan reports no errors and php-cs-fixer finds nothing to fix.

Out of scope: the open pull requests #3045, #3055 and #2713 also edit `Codex/RawProcessResult.php` (the `turn.failed` message, structured output, JSON Lines splitting); none touches `extractToolCalls()` or the removed method, so they should not conflict.
