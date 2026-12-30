# Build context

Part 1 of #4604 (#4983; design: [overview](../design/05-architecture/01-overview.md), Build job, "context figures"). A builder's context per turn grew mostly from long tool results that every later turn carries, not from the first-turn prompt. So each [build job](build-job.md) hands back what its first turn started with and which tool results were the largest, and its `build_job` ledger row records them. Only labels and sizes leave the job, never a result's text, a command's arguments or a path.

## What the job hands back

Only a Claude Code session has these figures; a [Codex session](build-job.md#a-codex-session) hands back none. After the session, `docker/job/build.sh` filters the CLI's stream (`$TMPDIR/session.jsonl`) a second time, after the [usage](build-usage.md), with the same `awk`, under `LC_ALL=C` and `timeout -k 5 30`, into `context.log` (`RunBuildJob::CONTEXT`):

```text
first_turn 32104
results 57 812345
largest 120034 Bash bin/check
largest 80211 Read -
```

- `first_turn`: the input, cache read and cache creation tokens of the stream's first `assistant` message, from the last record with that message id (the CLI writes one record per content block); `-` when that record lacks one of the three counts.
- `results`: the number of tool results and their bytes in all.
- `largest`: up to 5 lines, largest first, one for each result up to that limit: the result's bytes, the tool of the call it answers and, for a `Bash` call, the command's shape; `-` for any other tool.

A result's bytes are those of its `content` value as the stream holds it: JSON text with its quotes and escapes, a list of text blocks counted whole. A result is matched to its call by the call's `tool_use` id, so results that come in another order keep their call's labels; one without a call is `other -`.

The tool is one of `Agent`, `Bash`, `Edit`, `Glob`, `Grep`, `MultiEdit`, `NotebookEdit`, `Read`, `Skill`, `Task`, `TodoWrite`, `ToolSearch`, `WebFetch`, `WebSearch` and `Write`, otherwise `other` (`Build/Domain/ToolLabel`). The shape is the program the command starts with, after any leading `cd <folder> &&` or `;` and variable assignments: `bin/check`, `bin/console`, `vendor/bin/phpunit`, `vendor/bin/phpstan`, `vendor/bin/php-cs-fixer`, `vendor/bin/rector`, `git-add`, `git-commit`, `git-diff`, `git-grep`, `git-log`, `git-show`, `git-status` (any other git command is `git`), `cat`, `composer`, `find`, `grep`, `head`, `loop-precheck`, `ls`, `php`, `rg`, `sed`, `tail` or `wc`, otherwise `other` (`Build/Domain/CommandShape`).

The filter splits each line at its quotes, which `awk` does in one pass, and keeps at most 4 KiB of any string, so a stream of 20 MB with a result of 20 MB is read in about a second.

A filter that fails or is cut hands back no `context.log`, and `build.log` gets `no context figures are handed back: the session's stream could not be filtered`. Like the other hand-back files, a `context.log` the builder planted in the output is removed before the filter runs. A job killed during the session hands back none.

## How Intakt reads it

The builder can write the stream, so the figures are untrusted: they are recorded for people to read and never feed a decision.

`RunBuildJob` reads `context.log` for every job the runner ran, whatever the verdict, and `Build/Domain/ContextFigures::fromHandedBack()` accepts only the script's exact form: at most 1024 bytes, whole numbers of at most 15 digits without a leading zero, labels from the two lists, a shape on `Bash` lines only, sizes largest first, one line for each result up to 5.

The totals must fit: all results listed add up to the total, and with more than 5 each result left out is at most the smallest listed. Anything else is `malformed`, with no figures.

The outcome carries it as `BuildJobOutcome::$context`: null when the job handed back no `context.log` (an older script, a killed job, a refused output).

## Where it goes

`EndedStep::ofBuildJob()` and `ParkedTasks::park()` put it on the `build_job` row, for a passed, failed or `asked` step, under `context` ([Build task, The ledger](build-task.md#the-ledger)):

```json
"context":{"reading":"read","first_turn_tokens":32104,"tool_results":57,"tool_result_bytes":812345,"largest":[{"tool":"Bash","shape":"bin\/check","bytes":120034},{"tool":"Read","shape":null,"bytes":80211}]}
```

The payload is written with `json_encode()`'s defaults, so a `/` in a shape is stored as `\/`. A refused file gives `"context":{"reading":"malformed"}`. A row without the key has no figures. No reader of the ledger reads the key yet; read it from the `build_step_ended` rows.

## Tests

- `BuildScriptTest` runs the script with a scripted CLI: the first message counted once from its last record although a later turn is larger, results answered out of order matched to their calls by id and ranked by bytes with only the 5 largest listed, every label of the two enums written by the script, and a planted `context.log` replaced.
- `ContextFiguresTest` refuses unknown labels, a command with arguments, a shape on another tool, a list out of order or not matching the totals, over-long numbers and a file over 1024 bytes.
- `BuildTaskParksOnSqliteTest` runs the real script through the watch and reads the `build_job` row back from SQLite, without the result text, the raw command or the call ids; and stores the figures, or `malformed`, on the `asked` row.
