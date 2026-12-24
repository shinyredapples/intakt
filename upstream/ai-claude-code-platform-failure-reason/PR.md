Draft, not posted. The text of the pull request for the commit of `fix.patch`.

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
| License       | MIT

When the Claude Code CLI fails without an answer, it exits with 1 and its final `result` event says why only in the `result` text. Without a login, Claude Code 2.1.337 writes (cut to the fields that matter):

```json
{"type":"result","subtype":"success","is_error":true,"result":"Not logged in · Please run /login"}
```

`RawProcessResult` reads `errors`, which this event does not have, and then falls back to `subtype`, so the exception says:

```
Claude Code CLI process failed: "success"
```

With this change it says `Claude Code CLI process failed: "Not logged in · Please run /login"`, for `getData()` and `getDataStream()`. `errors` still comes first, and an event without `is_error: true` or without a result text still falls back to `subtype`, so the messages of the existing tests stay as they are.

Test, in `RawProcessResultTest`:

- `testGetDataFailureReportsResultTextOfAnErrorWithSubtypeSuccess`: the event above with exit code 1 gives the result text as the reason. It fails without the change.

To see it with the CLI, run `claude -p hi --output-format stream-json --verbose` with an empty `HOME` and no token in the environment.

Out of scope: the Codex bridge loses the reason of a failed turn in another way (#3042, #3045).
