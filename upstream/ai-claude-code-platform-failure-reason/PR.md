Posted as `symfony/ai#3303` on 2026-12-28. The commit of `fix.patch` and the text of the pull request.

Commit:

```
[Platform][ClaudeCode] Report the result text of a failed CLI run

When the Claude Code CLI fails without an answer, for example because it
is not logged in, its final result event has is_error true, no errors
and the subtype "success"; only the result text tells the reason. The
exception named the subtype, so its message read 'Claude Code CLI
process failed: "success"'. It now carries the result text of such an
event.
```

---

[Platform][ClaudeCode] Report the result text of a failed CLI run

| Q             | A
| ------------- | ---
| Bug fix?      | yes
| New feature?  | no
| Docs?         | no
| Issues        | -
| Use case      | Running Claude Code calls unattended. For 49 minutes every call failed and the log only said `Claude Code CLI process failed: "success"`, so a lost login, a limit and an outage looked the same.
| AI-assisted   | Claude Code with Claude Opus 5.6
| License       | MIT

When the Claude Code CLI fails without an answer, it exits with 1, and its final `result` event gives the reason only in the `result` text. Without a login, the event looks like this (cut to the fields that matter):

```json
{"type":"result","subtype":"success","is_error":true,"result":"Not logged in · Please run /login"}
```

`RawProcessResult` reads `errors`, which this event does not have, and then falls back to `subtype`:

```
before: Claude Code CLI process failed: "success"
after:  Claude Code CLI process failed: "Not logged in · Please run /login"
```

This applies to plain and streamed calls. `errors` still comes first. An event without `is_error: true` or without a result text still falls back to `subtype`.

The new test fails without the change. I also triggered the failure with the real CLI (2.1.358) and an empty `HOME`, plain and streamed, with the output above.

I ran the four `examples/claude-code` scripts against the real CLI. `chat`, `stream` and `toolcall-stream` pass. `token-metadata` stops with `Reached maximum number of turns (1)`, on `main` as well.
