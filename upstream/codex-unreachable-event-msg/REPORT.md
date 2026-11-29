# [Codex] The bridge parses `event_msg` lines that `codex exec --json` never writes

Cleanup prepared for symfony/ai after #2875 merged; nothing is filed. Versions: `symfony/ai-codex-platform` v1.0.0-BETA1 (Intakt's pin) and symfony/ai `main` 8f5f85343cf3, Codex CLI 0.166.0 (the recording) and openai/codex `main` 8b2a4a40a9fd, PHP 8.5.12.

## What happens

`RawProcessResult::extractToolCalls()` turns a line `{"type":"event_msg","payload":{"type":"mcp_tool_call_end",...}}` into a tool call, through the private `extractEventMessageToolCall()` added in symfony/ai#2015. The bridge reads the stdout of `codex exec --json`, whose own event stream is `ThreadEvent` lines and never holds an `event_msg` line (only model-written text on the opt-in `-o /dev/stdout` path can look like one); `event_msg` is the line format of Codex's session rollout files, and `mcp_tool_call_start`, which the branch pairs with `mcp_tool_call_end`, never existed. `PROOF.md` cites each fact. `reproduce.php` feeds the bridge such a line and prints:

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
- **Development branch:** still fails on symfony/ai `main` 8f5f85343cf3 (2026-11-23, contains #2875 as 1fc422e4); passes with `fix.patch` applied (`0 tool calls read from event_msg lines`, `REPRODUCTION PASSES`).
- **Checked:** 2026-11-29 against symfony/ai `main` 8f5f85343cf3 and the newest release v1.0.0-BETA1. Searches: symfony/ai pull requests, open and closed, for `Codex`, `event_msg` and `RawProcessResult`; issues, open and closed, for `event_msg` and `RawProcessResult`; the `main` commits on `src/platform/src/Bridge/Codex/` since #2875 (only 4534d559, the Symfony floor). The project prefers a fix pull request against `main` (pull request template, `CONTRIBUTING.md`).
- **Pull requests and commits:** symfony/ai#2015 (closed, added the branch), symfony/ai#2875 (merged, its review thread offers this cleanup), symfony/ai#3045, #3055 and #2713 (open, edit `Codex/RawProcessResult.php` outside `extractToolCalls()`); none removes the branch.
- **Reviewer agreement (owner decision 4):** the inline thread on `Codex/RawProcessResult.php` in #2875 ends with our reply of 2026-11-04 offering the cleanup "if you agree"; wachterjohannes did not answer there, then approved #2875 on 2026-11-06 ("Thank you"). That approval covers #2875, not this cleanup, so there is no agreement yet: the draft is not filed until he agrees in that thread. If he prefers to keep the branch or to remove it himself, the task closes with a link to his answer; if he asks for evidence, a reply built from `PROOF.md` goes to the owner for approval first.
- **Fix pull request:** fix pull request prepared, not filed until the agreement above. One bridge, one private method, the bridge suite tests it, no BC break, no `CHANGELOG.md` or `UPGRADE.md` entry. Prepared on symfony/ai `main` 8f5f85343cf3 as `fix.patch` and `PR.md`; `git am --keep-non-patch fix.patch` keeps the `[Platform][Codex]` prefix (a plain `git am` strips it). Run as upstream CI does (root `composer update`, the package's `vendor/autoload.php` pointing at the root's): `vendor/bin/phpunit -c src/platform/src/Bridge/Codex/phpunit.xml.dist --exclude-group integration` gives `OK (74 tests, 234 assertions)` (75 tests, 238 assertions on `main`), PHPStan with the bridge's `phpstan.dist.neon` `[OK] No errors`, `php-cs-fixer fix --dry-run` `Found 0 of 17 files that can be fixed`. The bridge's own `vendor/bin/phpunit` after `./link` fails one test the same way on `main` (`testBuildCommandTriggersDeprecationForAskForApproval`: "Too many levels of symbolic links", a loop the link makes in a scratch clone).
- **Decision:** waits for the reviewer's agreement in the #2875 thread (owner decision 4); then filed as a fix pull request from the owner's fork, after the owner approves the title, description and commit message.
