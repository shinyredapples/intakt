# [Codex] The bridge parses `event_msg` lines that `codex exec --json` never writes

Cleanup for symfony/ai after #2875 merged, `filed as pull request` [symfony/ai#3111](https://github.com/symfony/ai/pull/3111) on 2026-12-08. Versions: `symfony/ai-codex-platform` v1.0.0-BETA1 (Intakt's pin) and symfony/ai `main` 64041e11, Codex CLI 0.174.0 (the owner's run) and openai/codex 97c6e6c4d22f. <!-- upstream-link: the report points to the pull request that fixes its bug -->

## What happens

`RawProcessResult::extractToolCalls()` turns a line `{"type":"event_msg","payload":{"type":"mcp_tool_call_end",...}}` into a tool call, through the private `extractEventMessageToolCall()` added in `symfony/ai#2015`. The bridge reads the stdout of `codex exec --json`, where the CLI's own JSON event stream is `ThreadEvent` lines only and never holds an `event_msg` line. `event_msg` is the line format of the session files Codex writes, where the MCP events are `mcp_tool_call_begin` and `mcp_tool_call_end`; the `mcp_tool_call_start` that the branch pairs with `mcp_tool_call_end` does not exist. `PROOF.md` cites the sources. `reproduce.php` feeds the bridge such a line and prints:

```
1 tool calls read from event_msg lines
The bridge still parses event_msg lines, which codex exec --json never writes
```

## Expected

The bridge ignores the line like any other type it does not know, and `reproduce.php` reads no tool call from it.

## Effect in Intakt

None: Intakt runs `codex exec --json`, so the branch never runs. The reproduction only tracks the cleanup.

## Upstream status

- **Pinned versions:** still fails. `reproduce.php` with Intakt's autoloader (`symfony/ai-codex-platform` v1.0.0-BETA1) exits with 1 and prints the lines above.
- **Development branch:** symfony/ai `main` 64041e11 still has the branch: the test of the pull request fails there and passes with the fix (the owner's check of 2026-12-08, numbers below). `reproduce.php` itself last ran on `main` 8f5f85343cf3 on 2026-11-29: it failed there and passed with the same change to `RawProcessResult.php`.
- **Checked:** 2026-12-08 by the owner, before filing:
  - Codex source at openai/codex 97c6e6c4d22f: the CLI's own JSON event stream on `--json` stdout carries only `ThreadEvent` lines (`event_processor_with_jsonl_output.rs`, `exec_events.rs`), and the MCP events of the session files are `mcp_tool_call_begin` and `mcp_tool_call_end` (`protocol.rs`).
  - A real run of Codex CLI 0.174.0 with one MCP call and one shell command wrote 12 stdout lines, all `ThreadEvent` and none `event_msg`; its session file holds the `event_msg` lines.
- **Pull requests and commits:** `symfony/ai#3111` (Intakt's, open, removes the branch), `symfony/ai#2015` (closed, added the branch), `symfony/ai#2875` (merged, its review thread offers this cleanup). The open pull requests `symfony/ai#2713`, #3045, #3055 and #3107 edit the same file; each merges cleanly with `symfony/ai#3111` (the owner's check of 2026-12-08).
- **Reviewer agreement (owner decision 4):** set aside. The inline thread on `Codex/RawProcessResult.php` in #2875 ends with our offer of 2026-11-04 to remove the branch "if you agree"; wachterjohannes had not answered there in five weeks. The owner approved filing without that answer on 2026-12-08. The pull request names the thread and offers to fix the session-file path instead.
- **Fix pull request:** filed as `symfony/ai#3111`, "[Platform][Codex] Remove tool call parsing for event_msg lines", opened 2026-12-08 against `main`: one signed commit d6c09354 on `main` 64041e11, 2 files, +4/-41. `fix.patch` holds its diff and `PR.md` its description; the first lines of `PR.md` name the two places where the patch differs from the filed commit. No public API changes.
- **Tests of the fix (the owner's checks of 2026-12-08):** `testGetDataCollectsEventMessageMcpToolCalls` keeps its fixture, is renamed to `testGetDataIgnoresSessionFileEventLines` and asserts that no `tool_calls` key is set. The Codex bridge suite with that test fails on `main` (77 tests, 1 failure) and passes with the fix (76 tests, 237 assertions). PHPStan reports no errors and php-cs-fixer finds nothing to fix.
- **State on 2026-12-07:** not filed yet on that day; the owner's answer of 2026-11-04 on `event_msg` in the review thread of `symfony/ai#2875` had had no reply (GitHub REST API, #5874).
- **Decision:** `filed as pull request` [symfony/ai#3111](https://github.com/symfony/ai/pull/3111) on 2026-12-08, waiting for review. State on 2026-12-23: open, same head, not updated since 2026-12-08. Next step: the upstream review, then the release that contains it. <!-- upstream-link: the recorded decision points to the filed pull request -->
- **State on 2026-12-28:** `symfony/ai#3111` open, checks green, no review yet (read on GitHub, #6200).
