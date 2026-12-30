# When a build over its allowance stops

Progress, not spend, ends a build: one over its allowance keeps going while it makes progress, until the runaway ceiling or the per-task total applies ([Budget and model planner](../design/05-architecture/06-budget-and-model-planner.md), "Allowance per task"). Plain code in `src/Core/Build/Domain/` decides when a running build stops and names the cause.

The watch of a running build feeds it while the job runs and stops a build that makes no progress or is stuck in a pattern, reaches the runaway ceiling or reaches the per-task total ([below](#the-watch-of-a-running-build)); the pages follow with T60 (#1737). The limits are configured, and a recorded cause reaches the ledger (below).

## In short

- `BuildStopRule` decides from what a running build shows: a build at the per-task total stops with `per_task_total`, one at the ceiling with `runaway_ceiling`, and one over its allowance that makes no progress for the idle limit with `no_progress`.
- A build over its allowance stuck in a pattern of tool steps stops at once, before its idle time is over: `repeated_command`, `repeated_error` or `alternating_actions`, each recorded with the outcome cause `no_progress`; never while a check runs ([below](#a-stuck-pattern)).
- Progress is a change of content in the branch (whitespace, blank lines and where a line breaks do not count, a moved line does), a change of the failing tests, or a command of the session running. The live watch sees only content changes and running commands: failing test names are not available to it while the job runs.
- `RunningBuildWatch` looks every 30 seconds at the `progress` report `build.sh` writes, which holds the session's last tool steps beside whether a command runs; a missing or failed report is nothing new and shows no steps.
- The runaway ceiling and the per-task total rest on the orchestrator's clock; a token count can only bring their stop forward. A refused look is never progress and clears a reported running check, and it still asks the watch, so a builder that makes its running output unreadable is stopped on the same clock.
- A stop ends the session only with `SIGUSR1`; the script still bundles its commits. The cause is recorded only when the engine took the signal and `build.log` holds the script's stop line.
- The script's own cut at the session allowance stays the first stop, and the watch's ceiling in seconds is the backstop for a builder that defeated it: when the script's cut ends the session first, the job keeps the outcome that cut gives, with no watch cause recorded.

## The watch of a running build

`RunBuildJob` passes `JobRunner::run()` a `RunningBuildWatch` (in `src/Core/Build/UseCase/RunBuildJob/`) of its own for each run: it is no service, because it keeps the `BuildWatch` of one build between looks. The runner looks every 30 seconds ([Job containers, a watched job](job-containers.md#a-watched-job)).

The watch starts with the job, from no tokens and no progress, so a build that never shows progress is idle from its start, and its own time toward the ceiling and the per-task total starts on the orchestrator's clock. It takes the configured `BuildLimits` and the `TaskSoFar` on `BuildJob::$earlier`, which `BuildTask` reads with `EarlierBuildJobs` just before the job starts ([below](#earlier-build-jobs)). A job started with `intakt:build:run` carries a `TaskSoFar` of zero.

At each look the watch reads the `usage.log` written so far through `IsolatedSessionLog` and turns the output, with the progress report `build.sh` keeps in it ([Build job](build-job.md#in-the-container)), into a `BuildObservation` with `BuildJobObserver::observeRunning()`. It feeds `BuildStopRule::observe()` a `BuildProgress` with the session's total tokens as its token figure (no usage read counts as 0), then asks `stopCause()`.

A look whose output the runner refused (a link or a named pipe the builder left in the output folder) still asks the watch, through `JobWatcher::shouldWindDownSeeingNothing()`: the watch feeds `BuildStopRule::observeNothing()`, which takes it as no progress and keeps the last token figure, then asks `stopCause()` the same way, so the clock limits still hold and the refusal can only bring a stop forward:

1. A cause (`per_task_total`, `runaway_ceiling` or `no_progress`; never a stuck pattern, because a refused look drops the tool steps): the watch keeps the first one it finds and asks the runner to wind the job down, which sends `SIGUSR1`.

   Only when the engine took the signal (a 204, not the 409 of a job that ended meanwhile) does the runner call `JobWatcher::signalled()`, where the watch notes it. `build.sh` ends the session only, still bundles what it committed and logs the stop ([Build job](build-job.md#in-the-container)). The watch asks again at each later look.
2. No cause: the build goes on.

Once the job ended, `RunBuildJob` calls `RunningBuildWatch::recordTheStopShownIn()` with its output. It records the cause the watch kept, which can be any of the six, with `RecordedBuildStops::record()` only when the signal was taken and `build.log` holds the line `claude stopped by the orchestrator, its commits are kept`. `build.sh` logs that line only when its trap's own kill ended a session whose leader still ran (not reaped, not a zombie) and the session then ended by `SIGKILL`, status 137.

The engine also takes the signal while the script hands back after the session ended by itself, and the builder can write the line, so neither alone records a cause; a job that ended by itself carries none.

A forged `usage.log` or progress report can only change when its own build stops: showing progress it did not make delays the no-progress stop, hiding progress it made or showing a pattern it did not repeat brings the stop forward; a forged high count can only stop its own build early.

The ceiling and the per-task total rest on the orchestrator's clock and the times it wrote to the ledger, so the clock is the stop that always holds: a forged low or removed `usage.log` cannot put either off, and a token count can only bring one forward.

### Earlier build jobs

`EarlierBuildJobs::of(BuildRun)` (in `src/Core/Build/UseCase/BuildTask/`) gives the `TaskSoFar` of a task: it reads the task's `build_step_ended` rows of the same project from the ledger and groups them by run, leaving out the running one. A run's seconds are those between the times the orchestrator recorded its `clone` row and its `build_job` row, never a figure from the job's output; its tokens are the counts in the `usage` of its `build_job` row when that usage was read, otherwise none.

Fail closed: a run whose `clone` row passed and that has no `build_job` row (the orchestrator died during the job, or recording the row failed), a `build_job` row with no passed `clone` row, and a `build_job` row recorded before its `clone` row (compared by the millisecond stamp of the rows' UUIDv7 ids, because `recorded_at` keeps whole seconds) each count as one full session (`BuildLimits::SESSION_SECONDS`). A run whose `clone` row failed, or that has none, started no job and counts 0.

Rows written before a step's payload named its `run` cannot be paired by name: each `build_job` among them counts as one full session and ends at most one passed `clone` recorded before it, each passed `clone` left over counts as one more full session, and the tokens of those `build_job` rows count too.

Those rows are ordered by their recorded time alone, rows of the same second in the ledger's append order (`Ledger::readOfKindsMentioning()` returns them so), so a `build_job` never ends a `clone` appended after it. The token sum is held at `PHP_INT_MAX`.

A high token count an earlier build stored in the ledger can also bring a later build's per-task stop forward, never put it off, because the seconds come only from the orchestrator's times. `BuildTask` hands the result to the watch on `BuildJob::$earlier`, and `ContinuedBuildJob` adds each session of the same run that a usage limit or a rejected Codex login stopped (`TaskSoFar::plus()`). `EarlierBuildJobsTest` covers each rule, `EarlierBuildJobsOnSqliteTest` the stored times and the same-second order on SQLite.

## A stopped job keeps its commits

`RecordedBuildStops` in `src/Core/Build/UseCase/RunBuildJob/` holds the cause recorded for a job, keyed by the job's id (project and branch). `record()` stores it; `causeFor()` returns it and forgets it. The watch of a running build calls `record()` with the cause it kept once the job ended, when the engine took the signal and the job's `build.log` shows the script stopped the session.

`RunBuildJob` reads the cause after the job ends, also when the job failed, and puts it on `BuildJobOutcome::$stopCause`; a job without a stop carries null. When the runner was called and then throws `JobEventNotRecorded` or `DockerEngineFailed` (a job-end failure), `RunBuildJob` rethrows it as `BuildJobEndFailed` (in the same folder, a `ReportableFailure`), which keeps the original's message unchanged, holds the original as its previous exception and carries the cause read for the job on `$stopCause`, so the cause is still read once and the branch's next build never inherits it. Any other exception the runner throws still reads and forgets the cause and passes on as it is. The cause is read only for a job the runner was called with and did not refuse. A job that never reached the runner leaves the cause where it is, because it belongs to the build that holds the branch's job id, whatever failed and with whatever exception: resolving the model, checking the clone folder, reading the build script, writing the prompt file, or building the spec (for example `JobInput` refusing a relative prompt folder with `JobRefused`, or the gate's `registryHosts()` throwing). A job the runner refuses (`JobRefused`) does not read it either. Once the prompt file exists, it is removed on every path, a failed write of the prompt, a refused input and a failed gate included; after a job-end failure the prompt's removal runs before the rethrow and its own failure is dropped, so it cannot replace the failure and its cause. A `DockerEngineFailed` from the gate before the runner was called is not wrapped and reads no cause. The verdict does not change: a stopped session bundles what it committed like a session cut at its allowance, so its bundle and pull-request text go through the hand-back check, the pre-push check and the push as usual.

## The ledger names the cause

`BuildTask` writes the cause into the `stop_cause` key of the `build_job` step's `build_step_ended` row, as the `BuildStopCause` value (`no_progress`, `repeated_command`, `repeated_error`, `alternating_actions`, `runaway_ceiling` or `per_task_total`), through `UseCase/BuildTask/EndedStep`.

The row names it whether the step passed, failed or asked: the `asked` row that `ParkedTasks::park()` writes for a stopped job that ends with a question records its cause, and a stopped job that handed back no commit, whose question holds its login, whose earlier parked question could not be cleared, or whose parking the database refused (the failed row of a refused parking) still records its cause beside the failure.

A stopped job whose end failed (`BuildJobEndFailed`, from `JobEventNotRecorded` or `DockerEngineFailed` after the runner was called) records its cause in the failed row too, beside the same failure text as before.

Every other row, and the row of a job that was not stopped, holds `stop_cause: null`; rows written before this key existed lack it, and no reader reads it yet ([Build task, The ledger](build-task.md#the-ledger)). Beside it, the `usage` key holds the tokens the session reported in its `usage.log`, read in a separate process ([Build usage](build-usage.md)).

The same row also holds `cause`, the `OutcomeCause` the stop maps to: `no_progress` for it and the three stuck patterns, or `ceiling` for both ceilings ([Outcome causes](outcome-causes.md)).

## What a build job shows

`BuildJobObserver` in `src/Core/Build/UseCase/RunBuildJob/` turns the output of an ended job into a `BuildObservation`, and `RunBuildJob` puts it on `BuildJobOutcome::$observation` (null when the runner refused the output). `intakt:build:run -v` prints it.

While the job runs, `observeRunning()` makes one of the output written so far for the [watch](#the-watch-of-a-running-build): the clock's time, the usage read, no failing tests, and the content fingerprint and whether a command runs from the `progress` report (`RunBuildJob::PROGRESS`) that `build.sh` writes while the session runs ([Build job](build-job.md#in-the-container)). This one report's first two lines are a fingerprint of 40 or 64 lowercase hex digits or nothing, then `running` or `idle`; tool steps can follow them (below).

A report that is missing or not in exactly that form gives the fingerprint of the watch's latest look (`observeRunning()`'s third argument) and no command running. So it is nothing new: never progress and never a fresh start of the idle time, and a builder that breaks it only makes its own build look idle.

The same look reads the report's further lines into the observation's `RecentToolSteps`: at most 12 lines of `call`, `result` or `error`, each with a hash of 40 or 64 lowercase hex digits ([Build job](build-job.md#in-the-container)). They come in the same file as the running line, so the steps are never paired with whether a command ran at another moment.

A report that is missing or not in exactly that form shows no steps and no running command, so breaking it only makes the session look idle and less stuck. An ended job's observation shows no steps.

The observation keeps two parts apart: the builder's token count can bring the runaway ceiling or the per-task total forward, and the orchestrator's clock sets the latest stop for both:

1. `TrustedBuildFigures`: the time from the injected `ClockInterface`, and nothing else. Every file the job hands back is the builder's to write, `build.log` and `usage.log` included: it can truncate or replace either, so no token count from them is trusted ([Budget and model planner](../design/05-architecture/06-budget-and-model-planner.md)).
2. `UntrustedBuildFigures`: the `SessionUsage` that `IsolatedSessionLog` read from `usage.log` for the outcome ([Build usage](build-usage.md); that reader bounds the log's size, its memory and its sums, so the observation parses no log of its own), a fingerprint of the content the bundle's tips changed, the failing tests, whether a check runs and the session's recent tool steps.

`BundleTrees` takes the fingerprint. It looks only at the bundle's first 1 MiB and 1 byte, the hand-back check's header limit, and finds the header's end with `strpos`, so a file that is no bundle is never split into lines. It reads the build clone's head (`rev-parse --verify HEAD^{commit}`), the commit the build started from, because the clone is the job's read-only input, never the builder's copy. It then unbundles the file into a scratch bare repository of its own (`init --bare --template=`, under the system temp folder, removed afterwards), with the clone's objects as an alternate. `index-pack --fix-thin`, which `bundle unbundle` runs, copies each delta base a thin pack leaves out from the clone into the pack, so a small bundle can unpack to the size of the clone's largest objects. `bundle unbundle` therefore runs under `/bin/sh -c 'ulimit -f 131072 && exec "$@"'`: a write past 64 MiB in one file kills git. Every call goes through `HardenedGit` with a 30-second timeout.

For each distinct tip that `bundle unbundle` printed, at most 8, `ChangedFiles` reads `git diff --raw -z --no-abbrev --no-renames` from the start to the tip as git prints it: at most 10,000 files per tip and 64 KiB per field, and all tips' files together within 4 MiB, each file counted as its path plus 256 bytes, so deeply nested paths in a small bundle cannot fill the orchestrator's memory. A submodule pointer's side counts as no file, so a tracked file replaced by a pointer still shows its content removed, and a path that is a pointer on both sides is left out. One `git cat-file --batch` then streams every blob before and after, and `StrippedBlobs` hashes each with all whitespace, line breaks included, left out (SHA-256), one `BlobStream` step per chunk, so no blob is held whole; a file that did not exist counts as empty. A tip's hash covers each file whose stripped content changed, by its length-prefixed path and the hash of its new content, and the fingerprint hashes the sorted hashes of the tips that changed content. So an empty commit, also the build's first, and a commit that changes only whitespace, blank lines or where a line breaks leave the fingerprint as it was, and a commit that changes content, also one that only moves a line, changes it. No bundle, no change of content, no header end within the limit, more than 8 tips, more than 10,000 files in one tip, all tips' paths over their 4 MiB, a field over its limit, a pack over the file limit, a pack, blob or start git cannot read, a git that cannot start, a failed, killed or timed-out git call, or a scratch folder that cannot be written all give the empty fingerprint, never the commit ids.

`GitStream` reads the output of both commands, `git diff` and `git cat-file`, in pieces of at most 64 KiB, however fast git prints.

`BuildObservation::progress(int $tokensUsed)` gives the `BuildProgress` for `BuildStopRule` with the token figure from the caller; the watch passes the session's own count from `usage.log`. That count is the builder's to write, so it may only bring a stop forward: the ceiling and the per-task total also stop on the orchestrator's clock ([The order](#the-order)).

The gaps: the session's failing tests never reach the job's output, so no observation reports any; a running fingerprint is the report's (the stripped content of the changed files at the branch head), not the bundle's, so the two are never compared; a process the builder leaves in the background counts as a running command until it is older than the tool time limit; and an ended job's observation reports no check running.

In a [Codex session](build-job.md#a-codex-session) such a process counts only while the shell that started it runs, because only the leader of its own session counts there.

Two stop timings are known gaps that touch only the label or the logged status: an unrelated `SIGKILL` that reaches the session leader between the trap's `live_leader` check and its group kill, while a child still holds the group, is recorded as `no_progress`; and when `SIGUSR1` interrupts the wait and the trap's kill fails, a session that then exits with 127 is logged as 138, with no cause recorded.

## The classes

- `BuildLimits`: the allowance in tokens, the idle limit in seconds, the runaway ceiling in tokens, the per-task total in tokens and in seconds across continuations, and the ceiling in seconds. That defaults to 3300: `SESSION_SECONDS` (3000, the session allowance `RunBuildJob::ALLOWANCE_SECONDS` takes) plus `CEILING_MARGIN_SECONDS` (300); no setting. Every limit must be at least 1; a ceiling below the allowance, or a per-task total of seconds below `SESSION_SECONDS`, is refused with `BuildLimitsRefused`. The container builds it from configuration (below).
- `BuildObservation`, `TrustedBuildFigures` and `UntrustedBuildFigures`: what a build job showed, its trusted and untrusted figures apart ([What a build job shows](#what-a-build-job-shows)).
- `BuildProgress`: what the caller saw at one moment: tokens used by this build, a content fingerprint, the failing tests (failure output by test name), whether a check is running and the session's `RecentToolSteps` (none by default).
- `RecentToolSteps` and `ToolStep`: the session's last tool steps, each a call's fingerprint, its result's fingerprint and whether the result was an error, and the stuck pattern they show ([A stuck pattern](#a-stuck-pattern)).
- `TaskSoFar`: the seconds and tokens of the task's earlier build jobs.
- `BuildWatch`: the readonly state the caller keeps between looks: the limits, the `TaskSoFar`, when the watch started, the latest `BuildProgress` and when progress was last seen. `seeing()` takes a readable look; `seeingNothing()` takes a look whose output was refused. `BuildStopRule` is a shared service and keeps no state of one build.
- `BuildStopRule`: `startWatching()` begins a watch from the limits, the first `BuildProgress` and the `TaskSoFar` (no default), `observe()` returns the next watch for a new `BuildProgress`, `observeNothing()` the next watch for a look whose output was refused, and `stopCause()` returns a `BuildStopCause`, or null to let the build go on. Time comes only from the injected `ClockInterface`.
- `BuildStopCause`: `no_progress`, `repeated_command`, `repeated_error`, `alternating_actions`, `runaway_ceiling` or `per_task_total`.
- `RunningBuildWatch` (in `UseCase/RunBuildJob/`, a `JobWatcher`): the watch of one running build ([The watch of a running build](#the-watch-of-a-running-build)).

## The configured limits

The five limits are container parameters with defaults in `config/services.yaml`, named in `BuildServices`: `ALLOWANCE_TOKENS` (`intakt.build.allowance_tokens`, 5000000), `IDLE_SECONDS` (`intakt.build.idle_seconds`, 600), `CEILING_TOKENS` (`intakt.build.ceiling_tokens`, 20000000), `TASK_TOTAL_TOKENS` (`intakt.build.task_total_tokens`, 50000000) and `TASK_TOTAL_SECONDS` (`intakt.build.task_total_seconds`, 9000, three full sessions). No sizing sets them yet, so the defaults are starting points to tune from recorded stops.

`CheckBuildLimitsPass` in `src/Core/Build/Infrastructure/`, registered by `Kernel::addApplicationPasses()`, checks them when the container is built. It reads each parameter raw and refuses any value that is not a PHP `int` with `InvalidArgumentException` naming the parameter. That also refuses an `%env(int:...)%` value or a `%parameter%` reference, which are still strings at that point and would otherwise be known only when a build starts.

It then builds a `BuildLimits` from the five, so the domain rules apply unchanged, and catches only their `BuildLimitsRefused`, rethrown as an `InvalidArgumentException` that names the parameter section and keeps the refusal as its cause.

`config/services.yaml` defines the `BuildLimits` service from the five parameters, and `RunBuildJob` receives it as the readonly `$limits` and hands it to the watch of each run. The per-task total counts the time and the tokens of every earlier build job of the task, read from the ledger ([Earlier build jobs](#earlier-build-jobs)).

## What counts as progress

Each of these resets the idle time:

1. The content fingerprint changed. The caller computes it so that whitespace does not count, so an empty or whitespace-only commit leaves it as it was. While the job runs, it is the one of `build.sh`'s progress report.
2. The set of failing test names changed. The names are compared as a sorted set, so a failure of the same test with different output is not progress. The live watch never sees this one: failing test names are not available while the job runs, so it sees only content changes and running commands.
3. A check is running, or was running at the previous look: a long test run is never idle time. While the job runs, a check runs while the report says a command of the session runs.

A refused look (`BuildWatch::seeingNothing()`) is never progress, so the idle limit counts from the last readable look that showed progress.

It also clears a reported running check and the reported tool steps, because neither report can be confirmed any more: a readable look that shows the check ended counts as progress only when no refused look came after the report that the check was running, and steps kept without the check that ruled them out could stop a long test run.

## The order

`stopCause()` checks in this order and returns the first that applies:

1. The task's earlier jobs' seconds plus this build's time since the watch started, on the orchestrator's clock, reached the per-task total in seconds, or their tokens plus this build's tokens reached the per-task total in tokens: `per_task_total`.
2. This build's time since the watch started reached the ceiling in seconds (3300, 300 past the script's cut), or its tokens reached the runaway ceiling: `runaway_ceiling`.
3. The build is under its allowance, or a check is running: it goes on.
4. The latest look's tool steps show a stuck pattern: `repeated_error`, `repeated_command` or `alternating_actions`, whatever the time since the last progress.
5. No progress for the idle limit or longer: `no_progress`.

The ceiling and the per-task total stop a build whatever its progress, also while a check runs; a forged low token count is still caught by the time. A build under its allowance is never stopped for lack of progress. Each stop comes at the first look at or after its limit. A per-task total of exactly one session stops a first session with `per_task_total` at the moment of the script's cut.

## A stuck pattern

`RecentToolSteps::paired()` pairs each `call` of the report's tool steps with the result right after it. Anything else (a result without its call, two calls in a row) breaks the run, so only the steps after the last break count, and a call still waiting for its result leaves no steps. It keeps the last 6 steps. `stuckPattern()` then looks for:

1. The same error three times in a row, whatever the calls were: `repeated_error`.
2. The same step four times in a row: `repeated_command`.
3. Two steps with different calls taking turns for six steps: `alternating_actions`. One call whose result flips between two values is no pattern.

For `repeated_command` and `alternating_actions` a step is the same only when its call, its result and whether it failed are all the same; `repeated_error` compares only the results, each of which must have failed.

A running check rules every pattern out, because a long test run is progress; a refused look shows no steps (`BuildWatch::seeingNothing()` drops them with the running check), so only steps read at the latest readable look can stop a build. The counts are constants, with no setting.

Elapsed time is the whole seconds between the two Unix timestamps, with a second borrowed when the microseconds went backwards, all in integers, so a limit is reached exactly when that many seconds have passed. A sum is checked as the figure against the limit less the earlier figure, so a huge earlier total never turns into a float.

Tests: `tests/Core/Build/Domain/BuildStopRuleTest.php` moves a `MockClock` between looks to force each case, a start at a moment with microseconds that stops exactly at its limit and an earlier total of tokens near `PHP_INT_MAX` included.

`BuildStopRuleTest` also stops a build stuck in a pattern 30 seconds after its start and right after a content change, never one whose check runs or one under its allowance, lets the per-task total and the ceiling win over a pattern, drops the steps at a refused look (no stop for the steps of the look before it), and stops a build whose next readable look shows a pattern again.

`tests/Core/Build/Domain/RecentToolStepsTest.php` covers each pattern at its count and one step short of it, one command whose output alternates (no pattern), the pairing and its breaks.

`tests/Core/Build/Domain/BuildLimitsTest.php` covers the refused limits; `tests/Core/Build/Infrastructure/CheckBuildLimitsPassTest.php` covers the values the pass refuses and allows, and `tests/Core/Build/UseCase/RunBuildJob/BuildLimitsConfigTest.php` boots a kernel with other limits and shows `RunBuildJob` holding them.

`tests/Core/Build/UseCase/RunBuildJob/BuildJobObserverTest.php` covers each figure with a `MockClock` (the usage as the reader gave it, token reports in `build.log` not read, the clock's time, no bundle, a bundle without tips, failure lines in the log, no check running).

`BuildJobObserverTest` reads the tool steps of a progress report with 12 action lines, the steps and the running line of one report together, and shows none for a missing report, a report without action lines, an ended job, or one of 13 action lines, an unknown kind, a short or uppercase hash, no final line break or other text.

`tests/Core/Build/Domain/BuildObservationTest.php` shows the token figure taken from the caller whatever the usage says, and forged progress in the untrusted part still stopped at the ceiling, at the ceiling in seconds on the clock with a count of 0, and at the per-task total.

`tests/Core/Build/UseCase/RunBuildJob/BundleTreesTest.php` builds real bundles with git against a separate input clone. An empty commit, also the first, a commit of only whitespace or blank lines, a new file of only whitespace and a line wrapped across two keep the fingerprint. A commit that changes a file, moves an added line to the end of its file or changes the end of a line longer than git's output chunks changes it, and a long line hashes the same each time.

In `BundleTreesTest`, a bundle with one, two or 8 tips gives one fingerprint, and so does a tracked file replaced by a submodule pointer; 4,000 files under 200 directory levels are read growing peak memory by less than 32 MiB.

`BundleTreesTest` gives the empty fingerprint for no bundle, more than 8 tips, two tips of 50 files under 200 directory levels each that fit their room alone but not together, a pack git cannot read, a start the clone lacks, a thin bundle under 1 MiB whose 72 MiB base outgrows the file limit, and 8 MB of `x` lines without a header end, whose observation grows peak memory by less than 32 MiB.

`tests/Core/Build/UseCase/RunBuildJob/ChangedFilesTest.php` feeds raw diff output in chunks: an entry split across chunks, a submodule pointer left out, a field that is no entry or output cut short refused, 10,000 files read and 10,001 refused, a field of 64 KiB read and one byte more refused, also when its end arrives in the last chunk.

`ChangedFilesTest` also reads a file turned into a submodule pointer as removed, reads files that fill their room exactly and refuses one byte over, and lessens the room left by each path plus 256 bytes.

`tests/Core/Build/UseCase/RunBuildJob/StrippedBlobsTest.php` feeds `cat-file --batch` output in chunks: a blob split across chunks, a wrapped line hashing the same and a moved line not, two blobs in order, a blob of only whitespace hashing as no file, a missing object, a cut blob and a header over 88 bytes refused, a header of exactly 88 bytes read.

`RunBuildJobCommandTest` prints the clock line and the usage and content hash of one scripted build with `-v`, and none without. `RunBuildJobTest` shows the observation on an ended job's outcome and none for a refused output.

`tests/Core/Build/UseCase/RunBuildJob/RunBuildJobTest.php` and `tests/Core/Build/UseCase/BuildTask/BuildTaskTest.php` record each cause while the job runs and show the bundle handed back and pushed.

`BuildTaskTest` also shows each cause in the `build_job` row: passed, failed with no commit or an uncleared question (that test covers `per_task_total` only), and failed by a job-end failure (`JobEventNotRecorded` or `DockerEngineFailed`). It shows `stop_cause` null in every row of a run without a stop and in the failed row of an unstopped job-end failure.

`RunBuildJobTest` also shows a `DockerEngineFailed` from the gate leaving the branch's cause, a failed prompt removal not hiding the job-end failure and its cause, and `BuildJobEndFailed` carrying the cause, the original message and the original failure, and the branch's next build after it carrying no cause.

`tests/Core/Build/UseCase/BuildTask/BuildTaskParksOnSqliteTest.php` shows each cause in the failed row of a job with no commit on the install's database, and `runaway_ceiling` in the failed row of a job whose end event was not recorded.

For `no_progress`, `BuildTaskParksOnSqliteTest` shows the cause in the `asked` row of a stopped job that asks a question and in the failed row of one whose question cannot be stored (a refused parking: that case runs on SQLite only, because its trigger is written in SQLite, and is skipped on the other engines). `tests/Core/Build/UseCase/BuildTask/BuildRunTest.php` shows the payload naming each cause by its value.

`RunBuildJobTest` drives the watch through the build job with a runner that moves a `MockClock` before each look. A build over its allowance is stopped for no progress at the idle limit and not a second before, its bundle and text handed back with `no_progress`. A check running past the idle limit is not stopped; a build idle for the idle limit after its check ended is stopped.

A build under its allowance and one without a readable usage log are not stopped for no progress; one past its ceiling and its per-task total in tokens is stopped with `per_task_total`, which the rule checks first. One whose commits keep changing content is not stopped, and one idle for the idle limit after its last content change is stopped.

`RunBuildJobTest` also stops a build whose commits keep changing at the ceiling of 3300 seconds, and one whose `usage.log` is forged low or removed at the same ceiling. One whose earlier jobs' 7000 seconds plus its own 2000 reach the total of 9000 stops with `per_task_total`, whatever its log says. A token count at the ceiling or at the task's tokens less the earlier ones brings each stop forward. Each keeps its bundle.

`RunBuildJobTest` shows a build whose progress report repeats a step not stopped while its check runs past the idle limit, and stopped with `repeated_command` at the first look after the check ended. It shows a build past its token allowance that keeps making progress under every limit not stopped, and a session the script's own cut ended first recording no watch cause.

In `RunBuildJobTest` a report not in its exact form shows neither content nor a running command. A missing report after one of content is nothing new, so the stop still comes at the idle limit after that content.

A build whose running output is refused at every look, the first included, is still stopped at the ceiling of 3300 seconds and at the per-task total; a refused look between two that show the same content is no progress, so the idle stop still comes; and a refused look that asked to wind down leaves no cause when the log holds no stop line.

A stop the engine did not take leaves no cause, also when the log holds the stop line. So does a stop the engine took after the script had taken its result, so the log holds no stop line.

`BuildTaskParksOnSqliteTest` runs the real `build.sh`, its progress report taken every second, with a scripted CLI that commits and then idles, under `tests/Core/Build/WatchedBuildScriptRunner.php`. That runner looks at the output as the runner does, moves a `MockClock` 300 seconds per look from the first report that shows the commit and no command running, and sends the script `SIGUSR1`.

The test shows the looks `[false, false, true]`, the stop line in `build.log`, the commit in the bundle and `no_progress` in the `build_job` row on the install's database. A CLI that breaks git (an invalid line in `.git/config`) once a report shows its commit's fingerprint with its command running, and then ends that command and waits for the stop, gives the same looks and cause: the report that cannot be taken says `idle` with the last fingerprint.

With the clock moved 30 seconds per look, a CLI that writes the same tool step four times, the same error three times or two steps in turn six times, in the CLI's stream form with its own ids and usage each time, and then commits shows the looks `[true]`.

Each is stored with its cause (`repeated_command`, `repeated_error`, `alternating_actions`) and `cause` `no_progress`, its commit in the bundle. A CLI whose four steps differ is stopped with `no_progress` only at the 21st look, 600 seconds after its commit.

With the clock moved 1000 seconds per look, a CLI that writes no `usage.log` shows the looks `[false, false, false, true]`: only the look at 4000 seconds is past the 3300-second ceiling. It is stored with `runaway_ceiling`, its commit in the bundle. Two earlier runs whose `clone` passed and that have no `build_job` row count as two full sessions, so with a total of 8000 seconds the looks are `[false, true]`, stored with `per_task_total`.

A CLI that puts a link in the place of `question.json` in the output folder before it commits has every look refused: the runner then asks `shouldWindDownSeeingNothing()`, timing the look by the progress report read directly, which the watch never sees. The looks are `[false, false, false, true]`, all four refused, and since `build.sh` removes that name before it writes the output it hands back, the stop line is read and the job is stored with `runaway_ceiling`.

`ContainerJobRunnerTest` shows a watched job looked at every 30 seconds, signalled with `SIGUSR1` and never killed when its watcher asks, ending with the output it wrote. One never asked runs to its deadline unsignalled, and one whose waits keep breaking off is looked at once per interval.

One whose running output the runner would refuse still asks its watcher every 30 seconds, through `shouldWindDownSeeingNothing()`, and is signalled when it asks, while the output at its end is still refused.

A build whose running output is refused at every look, watched by a `RunningBuildWatch` with a ceiling of 100 seconds on the engine's `MockClock`, is signalled at the look at 120 seconds, the first at or past it.

One that ended before the engine took its signal (a 409) is not reported as signalled.

`tests/Core/Job/JobOutputDirectoriesTest.php` forces, through a stream wrapper, a file swapped after its check for a link or a named pipe, both refused, a file renamed away between its open and its check, refused under an error handler that throws like the orchestrator's, and a file grown past the limit, refused after one byte more than the limit, while one grown to exactly the limit is read.

`tests/Core/Git/Contract/GitStreamTest.php` runs real processes: 64 MiB printed at full speed arrive whole in small pieces, and input longer than a pipe holds arrives whole. A failed or missing command and a reader that stops early give nothing. A command is killed once its output is refused or its time is over, also after it closed its output, and one that ends after its time gives nothing.

A signal that reaches the reading process while the command is quiet does not end the read. A reader that throws leaves no command running.

`GitStreamTest` also covers the environment a command gets: the inherited variables that PHP's `getenv()` lists, with the call's variables over them and without those the call unsets. An empty value stays empty. Names that PHP reads as integer array keys, such as `95821`, are dropped, while numeric-looking names that stay strings, such as `01` and `1e3`, are kept. Inherited names with a `.`, a space or a `[` are missing, because `getenv()` does not list them.
