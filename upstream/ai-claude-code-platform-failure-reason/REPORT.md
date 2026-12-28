# [Platform][ClaudeCode] A failed CLI run is reported as "success" and its reason is lost

Versions: `symfony/ai-claude-code-platform` v1.0.0-BETA1 (83819ce82d64), `symfony/ai-platform` v1.0.0-BETA1, `symfony/process` v8.2.2, PHP 8.5.12, Claude Code CLI 2.1.337 (seen first with 2.1.332).

## What happens

When the Claude Code CLI fails without an answer, it exits with 1 and its final `type=result` event has `is_error: true`, the subtype `success` and no `errors`. Only the event's `result` text tells the reason. The CLI 2.1.337, run with an empty `HOME`, no token and no network, writes (cut to the fields that matter):

```json
{"type":"result","subtype":"success","is_error":true,"api_error_status":null,"terminal_reason":"api_error","result":"Not logged in · Please run /login"}
```

`RawProcessResult::extractResultError()` returns `errors` when present and the `subtype` otherwise, and reads neither `is_error` nor `result`. So `getData()` and `getDataStream()` both throw a `RuntimeException` that names a success. `reproduce.php` replays that event with exit code 1 and prints:

```
getData(): Claude Code CLI process failed: "success"
getDataStream(): Claude Code CLI process failed: "success"
The reason in the result text is lost: Not logged in · Please run /login
```

`ResultConverter` reads the same event right when the CLI exits with 0 (`Claude Code CLI error: "<result>"`), but a non-zero exit throws before it.

## Expected

`Claude Code CLI process failed: "Not logged in · Please run /login"`: the `result` text of an event with `is_error: true`, after `errors` and before the `subtype`.

## Effect in Intakt

On 2026-12-12 every Claude call of a running instance failed within seconds for 49 minutes, and each log line said only `Claude Code CLI process failed: "success"`, so an account limit, an outage and a lost login could not be told apart.

`src/Core/Ai/Infrastructure/FinishedProcessResult.php` now puts the `result` text, with credentials redacted, into the failure of a call in Intakt's own process. It stays until a Symfony AI release reads that text. A review job reads the CLI's events itself, without the bridge, so what `ReviewJob` logs does not depend on this bug.

## Upstream status

- **Pinned versions:** still fails. `php bin/console intakt:upstream:run` at `symfony/ai-*` v1.0.0-BETA1: `still fails  ai-claude-code-platform-failure-reason`.
- **Development branch:** still fails. `reproduce.php` with the autoloader of a scratch clone of `main` a31c1f6565cd (the bridge installed and `./link`ed to the clone's platform) prints the output above and exits 1; with `fix.patch` applied it prints `REPRODUCTION PASSES`.
- **Existing issue or pull request:** none found. The bridge reads the result event since #2465 (merged 2026-08-30), which covers `errors` and the subtype only. Closest: #3042 (open issue) and #3045 (open pull request), the same loss in the Codex bridge, whose reason is in another event. #2962 (open issue) names this event's fields for the response format only.
- **Pull requests and commits:** none fixes it (checked 2026-12-24). `git log v1.0.0-BETA1..origin/main -- src/platform/src/Bridge/ClaudeCode/` lists 11 commits (#2875, #2876, #2891, #2949, #2963 and smaller ones), and `extractResultError()` is unchanged between the two. Of the 139 open pull requests, fetched and compared by the files they change, only #2713 (JSON Lines on any platform) and #3056 (structured output) touch `RawProcessResult.php`, and neither changes how the reason is read.
- **Checked:** 2026-12-24 against `symfony/ai` `main` a31c1f6565cd (the default branch, 2026-12-22) and v1.0.0-BETA1 f620d0fc6790 (the newest release). Duplicate search in this repository's `upstream/` folders (none of the four `ai-claude-code-platform-*` folders covers it) and in `symfony/ai` issues and pull requests, open, merged and closed: `ClaudeCode`, `ClaudeCode is_error`, `ClaudeCode subtype`, `RawProcessResult`, `"Claude Code CLI process failed"`, `ClaudeCode error reason`, `ClaudeCode failure`, `ClaudeCode errors`, `ClaudeCode "exit code"`, `"Claude Code" is_error`, `"Claude Code" "success" exit`, `"claude-code" error result`, `extractResultError`, `createFailureException`, `is_error result subtype`, `"api_error_status"`, `"Not logged in"`.
- **Form and target:** a fix pull request against `main`, from the pull request template (`.github/PULL_REQUEST_TEMPLATE.md`: a bug fix needs no issue and changes no `CHANGELOG.md`).
- **Fix pull request:** `fix pull request ready`: `fix.patch` (applies to `main` a31c1f6565cd) and `PR.md`. One bridge, no changed signature, and the messages the bridge's tests pin stay. The new test fails without the fix (`Failed asserting that exception message 'Claude Code CLI process failed: "success"' contains ...`); the bridge's suite passes before (93 tests) and after (94 tests, 272 assertions); PHPStan reports no errors and php-cs-fixer finds nothing to fix. The template asks for the bridge's examples to be run against the real API; that needs a login and is left to the owner.
- **Checked:** 2026-12-28 against `symfony/ai` `main` b4adbb89e6b4: `reproduce.php` still fails there and passes with `fix.patch`. The bridge's suite passes with it (94 tests, 272 assertions, PHP 8.4 and 8.5). The CLI 2.1.358 with an empty `HOME` gives `"success"` without the fix and the login message with it, plain and streamed. Of the four `examples/claude-code` scripts, `token-metadata` stops at its one-turn limit with and without the fix; the others pass. No duplicate found (issues and pull requests, open and closed).
- **Decision:** `filed as pull request` `symfony/ai#3303` on 2026-12-28 and merged the same day (commit `a4891fe7bc`). No release has it yet. Next step: the release that contains it; then revisit `src/Core/Ai/Infrastructure/FinishedProcessResult.php`.
