Filed as [symfony/ai#3111](https://github.com/symfony/ai/pull/3111) on 2026-12-08 against `main`. The description below is the one filed, read on 2026-12-23. `fix.patch` holds the filed commit d6c09354 with its diff unchanged and two differences: the author line is the builder identity (as `upstream/README.md` asks), and the commit message, here and in the patch, names the session files' folder in words ("in the user's home directory") where the filed message gives its path. <!-- upstream-link: the record of the filed pull request points to it -->

Commit:

```
[Platform][Codex] Remove tool call parsing for event_msg lines

RawProcessResult also read tool calls from event_msg lines with an
mcp_tool_call_start or mcp_tool_call_end payload. codex exec --json
writes only ThreadEvent lines to stdout (thread.*, turn.*, item.* and
error). Lines of type event_msg with a payload are the format of the
session files Codex writes in the user's home directory, where the MCP
events are named mcp_tool_call_begin and mcp_tool_call_end.

MCP tool calls keep arriving as mcp_tool_call items in item.started
and item.completed events, which the bridge still reads. An event_msg
line is now ignored like any other line type the bridge does not know.
```

Title: `[Platform][Codex] Remove tool call parsing for event_msg lines`

| Q             | A
| ------------- | ---
| Bug fix?      | no
| New feature?  | no
| Docs?         | no
| Issues        | -
| License       | MIT

Follow-up to the review thread on `Codex/RawProcessResult.php` in #2875.

`RawProcessResult::extractToolCalls()` also reads tool calls from lines like `{"type":"event_msg","payload":{"type":"mcp_tool_call_end",...}}`, added in #2015. The bridge reads the stdout of `codex exec --json`, which does not contain such lines:

- In `--json` mode, stdout is written only by `emit(ThreadEvent)` ([event_processor_with_jsonl_output.rs](https://github.com/openai/codex/blob/97c6e6c4d22fb45d7a84fb2a2a5610c244c639f7/codex-rs/exec/src/event_processor_with_jsonl_output.rs#L114-L122)), and `ThreadEvent` has the types `thread.started`, `turn.started`, `turn.completed`, `turn.failed`, `item.started`, `item.updated`, `item.completed` and `error` ([exec_events.rs](https://github.com/openai/codex/blob/97c6e6c4d22fb45d7a84fb2a2a5610c244c639f7/codex-rs/exec/src/exec_events.rs#L9-L38)). The format before it (replaced in openai/codex#4525) printed `{"id": ..., "msg": {...}}` lines, without a top-level `type` ([event_processor_with_json_output.rs](https://github.com/openai/codex/blob/a0c37f5d07163de86a4ee1c6f9962d059b14a722/codex-rs/exec/src/event_processor_with_json_output.rs#L55-L58), [`Event`](https://github.com/openai/codex/blob/a0c37f5d07163de86a4ee1c6f9962d059b14a722/codex-rs/protocol/src/protocol.rs#L412-L417)).
- A run of Codex CLI 0.174.0 (the newest release) that made one MCP tool call and ran one shell command wrote 12 lines to stdout, all of them `ThreadEvent` types. The MCP call came as an `mcp_tool_call` item in `item.started` and `item.completed`. No line had the type `event_msg`.
- `event_msg` lines with a `payload` are the format of the session files Codex writes under `$CODEX_HOME/sessions` (by default in the user's home directory); the same run's session file has them. In that format the MCP events are named `mcp_tool_call_begin` and `mcp_tool_call_end` ([protocol.rs](https://github.com/openai/codex/blob/97c6e6c4d22fb45d7a84fb2a2a5610c244c639f7/codex-rs/protocol/src/protocol.rs#L1635-L1637)); there is no `mcp_tool_call_start`.

The change removes `extractEventMessageToolCall()`, its `match` arm and the `mcp_tool_call_start` condition. It replaces the test that fed the bridge an `event_msg` line with one that checks such a line is ignored; that test fails on `main`. No public API changes.

If you would rather read Codex session files, for example for the `duration` their `mcp_tool_call_end` event carries, I can fix this path instead (`mcp_tool_call_begin` for the start, plus the result) and close this PR. Separately, the method that reads the `item.*` events is named `extractLegacyToolCall()`, although that is the current format; happy to rename it here or in a follow-up.

Tests: the Codex bridge suite passes (76 tests), PHPStan reports no errors and php-cs-fixer finds nothing to fix. The open pull requests #2713, #3045, #3055 and #3107 also edit this file; each merges cleanly with this branch.
