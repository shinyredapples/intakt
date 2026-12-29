# Build usage

Plan task T49, part 3 (#1576; design: [Budget and model planner](../design/05-architecture/06-budget-and-model-planner.md), "Subscription CLIs are counted from their own logs"). A [build job](build-job.md) runs on a Claude Code or Codex subscription, which reports no usage to Intakt. After the job, Intakt reads the tokens the session spent from the job's `usage.log` and records them in the build job's ledger row, for the per-task total of the [build allowance](build-allowance.md).

## In short

- The build script filters the CLI's stream, or Codex's session files, with `awk` into `usage.log`: the id and the four counts of each message, written as the session runs and again after it.
- Intakt reads `usage.log` in a PHP child process with no environment, under byte, line, memory and time limits.
- Each message counts once by its id. A log without counts reads as `not_reported`, `malformed`, `too_large`, `line_too_long` or `reader_failed`, never as zero.
- The reading goes into the `usage` key of the build job's `build_step_ended` row. Nothing decides on it yet.

## What the job hands back

This section describes Claude Code; [Codex](#a-codex-session) differs in where the counts come from. The CLI runs with `--output-format stream-json --verbose`, so it writes one JSON record per line as the session runs. Each content block of a model message is one `"type":"assistant"` record carrying the message's `message.id` and `message.usage`; records that repeat an id belong to the same message. The stream also holds the CLI's other records (`system`, `user` with every tool result, the final `result`).

The build script writes the stream to `session.jsonl` in the job's work area, never into the output, and sends only the CLI's errors to `build.log`. It filters the stream with the image's `awk` (resolved in the system folders before the session, like `git`, and run under `LC_ALL=C`): for each `assistant` record the filter writes `{"type":"assistant","message":{"id":...,"usage":{...}}}` to `usage.log` in the output, and it drops every other line. So no tool result reaches `build.log`, which the console prints when a build fails, and the transcript never shares the output's byte limit with the bundle. The `usage.log` itself, a few hundred bytes per message, does count towards that limit (`JobOutputDirectories::MAX_BYTES`, 16 MiB for the whole output).

The filter runs twice. **During the session** the CLI's output goes through a pipe to `tee`, which copies it to `session.jsonl`, and on to the filter, which writes each record's line to `usage.log` whole and flushes it at once (`fflush()`; an `awk` that accepts `-W interactive`, such as `mawk`, gets it, because `mawk` otherwise reads a pipe in blocks). So a job the runner kills at its deadline, whose output the runner still reads, has already handed back the usage of every message the CLI logged. The filter runs in a session of its own and is not the script's child, so the watchdog's kill of the CLI's session and a kill of the script do not end it; it ends when the CLI's output closes. The script opens both files and the pipes before the session and removes the pipes' names, so the CLI stays the script's own child (its exit status and process group are the watchdog's) and the filter writes the files the script made, whatever the builder puts at their paths. The CLI starts only once the filter has answered an empty first line the script sends through the pipe (or after 5 seconds), so a record written at once is not held up by a filter that is still starting. Should the filter's `awk` end early, a second one reads the pipe to its end, so the CLI never writes into a pipe nobody reads. Without `awk`, `tee`, `/dev/fd` or `mkfifo` the CLI writes to `session.jsonl` directly and only the second run happens. **After the session**, when the script survived it, it waits for the filter (at most 5 seconds, because a process that left the session can hold the CLI's output open), removes the `usage.log` in the output (the builder could write there during the session) and filters `session.jsonl` again into a new one. It reads the stream only when it is a regular file and not a link (no builder process is left by then to swap it), bounded like the bundle step (30 seconds). When the image's `awk` is missing or lies in a folder the builder can write, or this filter fails or is cut, no `usage.log` is handed back and `build.log` says why; the reading is then `not_reported`.

The CLI writes each record as one line of compact JSON with its type first. The filter walks the line by its strings and brackets, so it reads only the `id` and `usage` keys of the `message` object itself and the four counts directly in that `usage`: a key of the same name in a tool input, before or after the message's own, does not count, and a message whose `usage` is no object gets none. Each of those keys is read only where JSON puts a key, after `{` or `,` (whitespace aside); a line where one follows anything else (a missing comma) is written as a record without an id, which the reader turns into `malformed`. The filter does not validate the whole line as JSON. A count that is not a plain whole number is left out, which the reader turns into `malformed`. A line that ends before its record does is the session's cut: it is not counted when it is the stream's last line, and the messages before it are; with a line after it, it is written as a record without an id, which the reader turns into `malformed`. An `assistant` line over 64 MiB is not looked into and is written as such a record too; any other line of any length (a tool result) is skipped.

## A Codex session

Codex (#6219) reports its usage on its stream only once, in the `turn.completed` event at the end. A session cut by its allowance, stopped, or ended at a vendor limit has no such event, and the event leaves out what the session's sub-agents spent. So the script reads the session files instead, which Codex writes under `$CODEX_HOME/sessions` as the session runs, one file per agent.

After each request to the vendor, Codex adds one `token_usage_record` line there. The script's `awk` filter turns each into one `assistant` record of the shape above, with the vendor's response id as the message id:

| In `usage.log` | From Codex's record |
|---|---|
| `input_tokens` | `input_tokens` less the two counts below, which Codex counts inside it |
| `cache_read_input_tokens` | `cached_input_tokens` |
| `cache_creation_input_tokens` | `cache_write_input_tokens` |
| `output_tokens` | `output_tokens`, reasoning included |

A record without a plain id, with a count that is missing or no whole number, or with more cached than sent tokens is written without them, so the reading is `malformed`. A line cut before its end is not counted when it is its file's last, and makes the reading `malformed` with a line after it. A request a sub-agent's file repeats counts once, by its id.

While the session runs, the progress reporter writes the file every 10 seconds, whole, through `usage.next` and a rename, each run bounded to 20 seconds. So a job the runner kills hands back what the last report counted, which misses the requests since then. After the session the script removes the file and filters again, within 30 seconds.

Only regular files named `*.jsonl` are read, never a link or a pipe. When they cannot be read, `build.log` gets `no usage is handed back: the session's files could not be filtered`. They are read only from a home the script made itself: when something stood at its path already, the CLI does not run and `build.log` gets `no usage is handed back: codex did not run`.

## What is read

`Domain/SessionLog::usageIn()` counts each message once by its id (the last record of an id gives its counts) and adds the messages up. A `result` line, where one is in the file, is not added on top, because its usage repeats the messages'. Every `assistant` record must carry a non-empty text `message.id` and a `message.usage` with `input_tokens`, `output_tokens`, `cache_read_input_tokens` and `cache_creation_input_tokens`, each a whole number from 0 to 10^15 (`BuildUsage::MOST`), and the sum of each count must stay within that bound (`BuildUsage::plus()`); otherwise the usage is `malformed`, never zero. A file without any `assistant` record is `not_reported`. Other lines are skipped. No model name is read: the job's model is the one the tier chose.

The records reach `usage.log` as the session runs, so a session cut at its allowance, or a job the runner kills at its deadline (`JobCause::TimedOut`), which writes no `result` line, still counts the messages it logged; a killed job hands back the file as the live filter left it, without the second run.

The allowance cuts the session long before the job's deadline, so the runner's kill of the whole container at the deadline only meets a script that already overran; it can then lose a record that was between `tee` and the filter at that instant, which no filter inside the container can prevent.

The file is untrusted, because the builder runs as the same user as the build script and can rewrite the stream and the output, so no start decision reads it. The runaway ceiling and the per-task total stop a build on the orchestrator's clock; a session's token count can bring either stop forward, never put it off ([When a build over its allowance stops](build-allowance.md#the-order)).

## The separate process

`UseCase/RunBuildJob/IsolatedSessionLog::usageIn()` reads the file in a child process:

- a file over 4 MiB (`IsolatedSessionLog::MAX_BYTES`) is `too_large` and no child starts: the whole file is refused, so every count of that build is lost, not only its tail. One filtered record takes a few hundred bytes, so this takes thousands of messages;
- the child is the PHP executable Symfony's `PhpExecutableFinder` finds, run with `-d memory_limit=64M -r`, loading only the application's autoloader (no kernel, no `.env` file) and calling `Domain/SessionLog::usageIn()` on the file, which it gets on standard input;
- every variable of the orchestrator's environment is unset for it, because that environment holds the credentials;
- it is stopped after 5 seconds (`IsolatedSessionLog::SECONDS`);
- `SessionLog` walks the file one line at a time, so a file of millions of short lines stays within the memory limit; a line over 1 MiB (`SessionLog::MAX_LINE_BYTES`) makes it `line_too_long`, and a line nested deeper than 16 levels is skipped.

The child prints one JSON line. `Domain/SessionUsage::fromAnswer()` checks it like any untrusted text: only `read` with valid counts, `not_reported`, `malformed` or `line_too_long` count; anything else, a child that fails, runs out of memory, is stopped or cannot start is `reader_failed`.

## Where it goes

`RunBuildJob` reads `usage.log` (`RunBuildJob::USAGE`) for every job the runner ran, whatever the verdict, and puts the result on `BuildJobOutcome::$usage` as a `SessionUsage`: the `UsageReading` and, when read, the `BuildUsage` counts. A job without a `usage.log` is `not_reported`; usage records in `build.log` are not counted. A job whose output the runner refused carries none (null), because nothing was read. A build that [went on with another account](build-task.md#a-build-at-its-accounts-limit) carries the sum of its sessions (`SessionUsage::plus()`).

`BuildTask` writes it into the `usage` key of the build job step's `build_step_ended` row (`EndedStep::ofBuildJob()`); for a parked task, `ParkedTasks::park()` writes it into the `asked` row it appends instead, from the `?BuildJobOutcome` it gets.

The key holds `reading` and the four counts; a reading without counts (`not_reported`, `malformed`, `too_large`, `line_too_long`, `reader_failed`) holds the reading and four nulls.

The whole key is null when nothing was read: on every row of another step, on the row of a job that never ran or whose end failed, on the row of a job whose output the runner refused, and on an `asked` row without a job outcome.

`Contract/BuildJobTokens::in()` reads the key of a `build_job` row and gives the sum of its counts, or null when the usage is missing or was not read. Two readers use it, so both count the same tokens:

- `EarlierBuildJobs` adds the counts of a task's earlier build jobs into `TaskSoFar`, an unknown one as none; the watch of a running build does not use that total yet (#3965, planned).
- The [task report](task-report.md) adds up the tokens of a merged task, and marks the sum as a minimum when one is unknown.

## The console door

`php bin/console intakt:build:usage <log>` (`UseCase/ReadBuildUsage/ReadBuildUsageCommand`) reads a kept `usage.log`, or any file of the CLI's stream, the same way. A link, a folder, a named pipe or another file that is not regular is refused without being read. The command checks the path, opens it without waiting (so a named pipe put in its place never holds the command), and reads it only when the opened file is the one it checked (same device and inode, a regular file), so a path swapped for a link or a pipe after the check is refused as "could not be read, or was replaced after it was checked". It checks the path once more after the open, so a link to the checked file itself, put at its path, is refused the same way. It reads at most 4 MiB and one byte from that handle, so a file that grows after the check never reaches memory whole; the extra byte makes it `too_large`. It prints `reading read`, one `<count name> <number>` line per count and `total <sum>`, and exits with 0; otherwise it prints `usage not read: <reading>` (or why the file was not read) and exits with 1.

## Tests

`tests/Core/Build/Domain/SessionLogTest.php` covers the records `m1`, `m1`, `m2` counting two messages, a cut log without a `result` line, a repeated id counted once, the `result` line not added, a log with only a `result` line, each malformed count (negative, fractional, text, missing, over the bound, a list, null), a record without a usable id, a count at the bound, a sum past it, a record nested too deep, a line at and one byte over the line limit, and the reader's answer: kept readings, refused ones, and the payload. `tests/Core/Build/UseCase/RunBuildJob/IsolatedSessionLogTest.php` runs the real child: a sample log read, a log of exactly 4 MiB in two million lines read, one byte more refused without a child, a long line refused by the child, and, with a stand-in autoloader, an empty environment, the memory limit, the time limit and an invalid answer. `tests/Core/Build/BuildScriptTest.php` runs the build script: tool results and the `result` text stay out of `build.log` and `usage.log` holds only ids and usage, a script killed during the session (the scripted CLI kills it once the output holds the record) has handed back that record, a tool result over the reader's line limit and one over the filter's still leave every message's usage, a message over the filter's limit gives `malformed`, a record cut before its end is not counted as the last line and gives `malformed` with a line after it, a count that is not a plain whole number is left out, the counts come from the message's usage and not from a tool input before or after it, a null usage gives `malformed`, usage keys after `{` or `,` (with or without whitespace) are read while a missing comma before the `id`, the `usage` or a count gives `malformed`, a stream replaced by a link or a named pipe and an `awk` the builder could write hand back no usage, and a planted `usage.log` is replaced. `RunBuildJobTest` shows the usage of `usage.log` on the outcome, usage records in `build.log` not counted, `not_reported` for a killed job without a `usage.log`, the counts of a job killed at its deadline with one, and none for a refused output; `BuildRunTest` the payload; `BuildTaskParksOnSqliteTest` the counts in the `asked` row on the install's database; `ReadBuildUsageCommandTest` the command on the committed sample, cut and malformed logs in `tests/Core/Build/Fixtures/build-logs/`, an oversized log, a log that grows past the limit after the check (through the stream wrapper `GrowingLog`, which counts the bytes the command reads), a log replaced by a link, by a link to the checked file itself or by a named pipe after the check (through the stream wrapper `SwappedLog`), a link, a named pipe, a folder, a missing path and an unreadable file.

For a [Codex session](#a-codex-session), `BuildScriptTest` covers a repeated request, records without a usable id or count, a cut line at a file's end and before another line, a link and a named pipe among the files, a planted `usage.log` and a script killed during the session. `CodexBuildOnSqliteTest` shows the counts in the `build_job` row, also after a usage limit.
