# When a build over its allowance stops

Progress, not spend, ends a build: one over its allowance keeps going while it makes progress, until the runaway ceiling or the per-task total applies ([Budget and model planner](../design/05-architecture/06-budget-and-model-planner.md), "Allowance per task"). Plain code in `src/Core/Build/Domain/` decides when a running build stops and names the cause.

The watch of a running build feeds it while the job runs and stops a build at the per-task total, at the runaway ceiling, or when it makes no progress ([below](#the-watch-of-a-running-build)). The limits are configured, and a recorded cause reaches the ledger (below).

## In short

- `BuildStopRule` decides from what a running build shows: the per-task total stops it with `per_task_total`, the runaway ceiling with `runaway_ceiling`, and no progress for the idle limit, over its allowance, with `no_progress`.
- The ceiling and the per-task total always hold on the orchestrator's clock and the ledger's own row times. A token count from `usage.log` can only bring them forward.
- Progress is a change of content in the branch or a command of the session running.
- `RunningBuildWatch` is looked at every 30 seconds, so a stop comes at most one look after its limit. A stop ends the session only with `SIGUSR1`, and the script still bundles its commits. The cause is recorded only when the engine took the signal and `build.log` holds the script's stop line.

## The watch of a running build

`RunBuildJob` passes `JobRunner::run()` a `RunningBuildWatch` (in `src/Core/Build/UseCase/RunBuildJob/`) of its own for each run: it is no service, because it keeps the `BuildWatch` of one build between looks. The runner looks every 30 seconds, the precision of every watch stop: a stop may come up to one look after its limit ([Job containers, a watched job](job-containers.md#a-watched-job)).

`build.sh` keeps its own cut at the same allowance, counted from the script's start, a little after the job's; the watch's ceiling holds even for a builder that defeated that cut. When the script's cut ends the session first, the job keeps the outcome that cut gives, with no watch cause recorded.

The watch starts with the job, from no session tokens and no progress, so a build that never shows progress is idle from its start. It takes the configured `BuildLimits` and the job's `TaskSoFar` (`BuildJob::$earlier`): the seconds and tokens of the task's earlier build jobs ([below](#the-task-so-far)). The time since the watch started, on the injected clock, is this build's time for both time stops.

At each look the watch reads the `usage.log` written so far through `IsolatedSessionLog` and turns the output, with the progress report `build.sh` keeps in it ([Build job](build-job.md#in-the-container)), into a `BuildObservation` with `BuildJobObserver::observeRunning()`. It feeds `BuildStopRule::observe()` a `BuildProgress` with the session's tokens and the earlier jobs' tokens plus the session's (no usage read counts as 0), then asks `stopCause()`.

When the runner would refuse the output, the watch gets none: it observes the last progress again with no check running, so nothing counts as progress and a check reported running before does not hold off the idle limit, and still asks `stopCause()`. Its answer:

1. Any cause: the watch keeps the first one and asks the runner to wind the job down, which sends `SIGUSR1`. Only when the engine took the signal (a 204, not the 409 of a job that ended meanwhile) does the runner call `JobWatcher::signalled()`, where the watch notes it. `build.sh` ends the session only, still bundles what it committed and logs the stop ([Build job](build-job.md#in-the-container)).
2. No cause: the build goes on.

Once the job ended, `RunBuildJob` calls `RunningBuildWatch::recordTheStopShownIn()` with its output. It records the cause the watch kept, which can be any of the three, with `RecordedBuildStops::record()` only when the signal was taken and `build.log` holds the line `claude stopped by the orchestrator, its commits are kept`. `build.sh` logs that line only when its trap's own kill ended a session whose leader still ran (not reaped, not a zombie) and the session then ended by `SIGKILL`, status 137.

The engine also takes the signal while the script hands back after the session ended by itself, and the builder can write the line, so neither alone records a cause; a job that ended by itself carries none.

A forged `usage.log` or progress report can only change when its own build stops, never keep it past the ceiling or the per-task total: those always hold on time. Showing progress it did not make delays only the no-progress stop; a forged high count stops its own build early; a forged low or removed count leaves the time stops as they are.

## The task so far

`EarlierBuildJobs` in `src/Core/Build/UseCase/BuildTask/` reads the task's `build_step_ended` rows from the ledger (narrowed with `BuildRun::taskMention()`, then matched on project and task) and leaves out the current run. `BuildTask` hands its `TaskSoFar` to the `BuildJob`; a job run with `intakt:build:run` has none.

An earlier job's seconds run from its run's `clone` row to its `build_job` row, both stamped by the ledger with the orchestrator's clock, never from anything the job handed back. A `build_job` row without a `clone` row of its run before it, or without a run id, counts as one full session (`BuildLimits::SESSION_SECONDS`, 3000).

So does a run whose `clone` passed and that has no `build_job` row: its job may still run, or the orchestrator stopped before recording its end. A bug parked for missing parts before its job started counts the few seconds from its `clone` row to its `asked` row, which can only bring the total forward. The tokens are the totals of the rows' `usage` keys; a row without readable counts adds none.

`BuildTask` reads the task so far after it recorded the run's `clone` row. Of two runs of a task that overlap, the one that reads last therefore sees the other's `clone` row and counts it as a full session, so they cannot both spend the same time left.

## A stopped job keeps its commits

`RecordedBuildStops` in `src/Core/Build/UseCase/RunBuildJob/` holds the cause recorded for a job, keyed by the job's id (project and branch). `record()` stores it; `causeFor()` returns it and forgets it. The watch of a running build calls `record()` for its stop once the job ended, when the engine took the signal and the job's `build.log` shows the script stopped the session.

`RunBuildJob` reads the cause after the job ends, also when the job failed, and puts it on `BuildJobOutcome::$stopCause`; a job without a stop carries null. When the runner was called and then throws `JobEventNotRecorded` or `DockerEngineFailed` (a job-end failure), `RunBuildJob` rethrows it as `BuildJobEndFailed` (in the same folder, a `ReportableFailure`), which keeps the original's message unchanged, holds the original as its previous exception and carries the cause read for the job on `$stopCause`, so the cause is still read once and the branch's next build never inherits it. Any other exception the runner throws still reads and forgets the cause and passes on as it is. The cause is read only for a job the runner was called with and did not refuse. A job that never reached the runner leaves the cause where it is, because it belongs to the build that holds the branch's job id, whatever failed and with whatever exception: resolving the model, checking the clone folder, reading the build script, writing the prompt file, or building the spec (for example `JobInput` refusing a relative prompt folder with `JobRefused`, or the gate's `registryHosts()` throwing). A job the runner refuses (`JobRefused`) does not read it either. Once the prompt file exists, it is removed on every path, a failed write of the prompt, a refused input and a failed gate included; after a job-end failure the prompt's removal runs before the rethrow and its own failure is dropped, so it cannot replace the failure and its cause. A `DockerEngineFailed` from the gate before the runner was called is not wrapped and reads no cause. The verdict does not change: a stopped session bundles what it committed like a session cut at its allowance, so its bundle and pull-request text go through the hand-back check, the pre-push check and the push as usual.

## The ledger names the cause

`BuildTask` writes the cause into the `stop_cause` key of the `build_job` step's `build_step_ended` row, as the `BuildStopCause` value (`no_progress`, `runaway_ceiling` or `per_task_total`), through `UseCase/BuildTask/EndedStep`. The row names it whether the step passed, failed or asked: the `asked` row that `ParkedTasks::park()` writes for a stopped job that ends with a question records its cause, and a stopped job that handed back no commit, whose earlier parked question could not be cleared, or whose parking the database refused (the failed row of a refused parking) still records its cause beside the failure. A stopped job whose end failed (`BuildJobEndFailed`, from `JobEventNotRecorded` or `DockerEngineFailed` after the runner was called) records its cause in the failed row too, beside the same failure text as before. Every other row, and the row of a job that was not stopped, holds `stop_cause: null`; rows written before this key existed lack it, and no reader reads it yet ([Build task, The ledger](build-task.md#the-ledger)). Beside it, the `usage` key holds the tokens the session reported in its `usage.log`, read in a separate process ([Build usage](build-usage.md)).

## What a build job shows

`BuildJobObserver` in `src/Core/Build/UseCase/RunBuildJob/` turns the output of an ended job into a `BuildObservation`, and `RunBuildJob` puts it on `BuildJobOutcome::$observation` (null when the runner refused the output). `intakt:build:run -v` prints it.

While the job runs, `observeRunning()` makes one of the output written so far for the [watch](#the-watch-of-a-running-build): the clock's time, the usage read, no failing tests, and the content fingerprint and whether a command runs from the `progress` report (`RunBuildJob::PROGRESS`) that `build.sh` writes while the session runs ([Build job](build-job.md#in-the-container)). The report has two lines: a fingerprint of 40 or 64 lowercase hex digits or nothing, then `running` or `idle`.

A report that is missing or not in exactly that form gives the fingerprint of the watch's latest look (`observeRunning()`'s third argument) and no command running. So it is nothing new: never progress and never a fresh start of the idle time, and a builder that breaks it only makes its own build look idle.

The observation keeps two parts apart, so a figure the builder can forge never holds back the runaway ceiling or the per-task total:

1. `TrustedBuildFigures`: the time from the injected `ClockInterface`, and nothing else. Every file the job hands back is the builder's to write, `build.log` and `usage.log` included: it can truncate or replace either, so no token count from them is trusted ([Budget and model planner](../design/05-architecture/06-budget-and-model-planner.md)).
2. `UntrustedBuildFigures`: the `SessionUsage` that `IsolatedSessionLog` read from `usage.log` for the outcome ([Build usage](build-usage.md); that reader bounds the log's size, its memory and its sums, so the observation parses no log of its own), a fingerprint of the content the bundle's tips changed, the failing tests and whether a check runs.

`BundleTrees` takes the fingerprint. It looks only at the bundle's first 1 MiB and 1 byte, the hand-back check's header limit, and finds the header's end with `strpos`, so a file that is no bundle is never split into lines. It reads the build clone's head (`rev-parse --verify HEAD^{commit}`), the commit the build started from, because the clone is the job's read-only input, never the builder's copy. It then unbundles the file into a scratch bare repository of its own (`init --bare --template=`, under the system temp folder, removed afterwards), with the clone's objects as an alternate. `index-pack --fix-thin`, which `bundle unbundle` runs, copies each delta base a thin pack leaves out from the clone into the pack, so a small bundle can unpack to the size of the clone's largest objects. `bundle unbundle` therefore runs under `/bin/sh -c 'ulimit -f 131072 && exec "$@"'`: a write past 64 MiB in one file kills git. Every call goes through `HardenedGit` with a 30-second timeout.

For each distinct tip that `bundle unbundle` printed, at most 8, `ChangedFiles` reads `git diff --raw -z --no-abbrev --no-renames` from the start to the tip as git prints it: at most 10,000 files per tip and 64 KiB per field, and all tips' files together within 4 MiB, each file counted as its path plus 256 bytes, so deeply nested paths in a small bundle cannot fill the orchestrator's memory. A submodule pointer's side counts as no file, so a tracked file replaced by a pointer still shows its content removed, and a path that is a pointer on both sides is left out. One `git cat-file --batch` then streams every blob before and after, and `StrippedBlobs` hashes each with all whitespace, line breaks included, left out (SHA-256), one `BlobStream` step per chunk, so no blob is held whole; a file that did not exist counts as empty. A tip's hash covers each file whose stripped content changed, by its length-prefixed path and the hash of its new content, and the fingerprint hashes the sorted hashes of the tips that changed content. So an empty commit, also the build's first, and a commit that changes only whitespace, blank lines or where a line breaks leave the fingerprint as it was, and a commit that changes content, also one that only moves a line, changes it. No bundle, no change of content, no header end within the limit, more than 8 tips, more than 10,000 files in one tip, all tips' paths over their 4 MiB, a field over its limit, a pack over the file limit, a pack, blob or start git cannot read, a git that cannot start, a failed, killed or timed-out git call, or a scratch folder that cannot be written all give the empty fingerprint, never the commit ids.

`GitStream` reads the output of both commands, `git diff` and `git cat-file`, in pieces of at most 64 KiB, however fast git prints.

`BuildObservation::progress(int $tokensUsed, int $taskTokensUsed)` gives the `BuildProgress` for `BuildStopRule` with both token figures from the caller: the watch passes the session's count and the earlier jobs' tokens plus that count. Both can only bring a stop forward, because the time stops hold whatever they say.

The gaps: the session's failing tests never reach the job's output, so no observation reports any; a running fingerprint is the report's (the stripped content of the changed files at the branch head), not the bundle's, so the two are never compared; a process the builder leaves in the background counts as a running command until it is older than the tool time limit; and an ended job's observation reports no check running.

Two stop timings are known gaps that touch only the label or the logged status: an unrelated `SIGKILL` that reaches the session leader between the trap's `live_leader` check and its group kill, while a child still holds the group, is recorded as `no_progress`; and when `SIGUSR1` interrupts the wait and the trap's kill fails, a session that then exits with 127 is logged as 138, with no cause recorded.

## The classes

- `BuildLimits`: the allowance in tokens, the idle limit in seconds, the runaway ceiling in tokens, and the per-task total in tokens and in seconds across continuations; `SESSION_SECONDS` (3000) is the session's time allowance, which `RunBuildJob` hands `build.sh` and the ceiling rests on. Every limit must be at least 1; a ceiling below the allowance, or a per-task total in seconds below `SESSION_SECONDS`, is refused with `BuildLimitsRefused` (an `InvalidArgumentException` in `src/Core/Build/Domain/`). The container builds it from configuration (below).
- `TaskSoFar`: the seconds and tokens of the task's earlier build jobs ([The task so far](#the-task-so-far)).
- `BuildObservation`, `TrustedBuildFigures` and `UntrustedBuildFigures`: what a build job showed, its trusted and untrusted figures apart ([What a build job shows](#what-a-build-job-shows)).
- `BuildProgress`: what the caller saw at one moment: tokens used by this build, tokens used by the task across its continuations, a content fingerprint, the failing tests (failure output by test name) and whether a check is running.
- `BuildWatch`: the readonly state the caller keeps between looks: the limits, the latest `BuildProgress`, when progress was last seen, when the watch started and the `TaskSoFar`. `BuildStopRule` is a shared service and keeps no state of one build.
- `BuildStopRule`: `startWatching()` begins a watch, `observe()` returns the next watch for a new `BuildProgress`, `observeNothing()` the next one for a look whose output was refused (no progress, no check running), and `stopCause()` returns a `BuildStopCause`, or null to let the build go on. Time comes only from the injected `ClockInterface`.
- `BuildStopCause`: `no_progress`, `runaway_ceiling` or `per_task_total`.
- `RunningBuildWatch` (in `UseCase/RunBuildJob/`, a `JobWatcher`): the watch of one running build ([The watch of a running build](#the-watch-of-a-running-build)).

## The configured limits

The five limits are container parameters with defaults in `config/services.yaml`, named in `BuildServices`:

- `ALLOWANCE_TOKENS` (`intakt.build.allowance_tokens`, 5000000)
- `IDLE_SECONDS` (`intakt.build.idle_seconds`, 600)
- `CEILING_TOKENS` (`intakt.build.ceiling_tokens`, 20000000)
- `TASK_TOTAL_TOKENS` (`intakt.build.task_total_tokens`, 50000000)
- `TASK_TOTAL_SECONDS` (`intakt.build.task_total_seconds`, 9000, three full sessions)

No sizing sets them yet, so the defaults are starting points to tune from recorded stops.

`CheckBuildLimitsPass` in `src/Core/Build/Infrastructure/`, registered by `Kernel::addApplicationPasses()`, checks them when the container is built. It reads each parameter raw and refuses any value that is not a PHP `int` with `InvalidArgumentException` naming the parameter. That also refuses an `%env(int:...)%` value or a `%parameter%` reference, which are still strings at that point and would otherwise be known only when a build starts.

The pass then builds a `BuildLimits` from the five, so the domain rules apply unchanged, and catches only their `BuildLimitsRefused`, rethrown as an `InvalidArgumentException` that names the parameter section and keeps the refusal as its cause.

`config/services.yaml` defines the `BuildLimits` service from the five parameters, and `RunBuildJob` receives it as the readonly `$limits` and hands it to the watch of each run.

## What counts as progress

Each of these resets the idle time:

1. The content fingerprint changed. The caller computes it so that whitespace does not count, so an empty or whitespace-only commit leaves it as it was. While the job runs, it is the one of `build.sh`'s progress report.
2. The set of failing test names changed. The names are compared as a sorted set, so a failure of the same test with different output is not progress. The live watch never sees this one: failing test names are not available while the job runs, so it sees only content changes and running commands.
3. A check is running, or was running at the previous look: a long test run is never idle time. While the job runs, a check runs while the report says a command of the session runs.

## The order

`stopCause()` checks in this order and returns the first that applies:

1. The earlier jobs' seconds plus this build's time reached the per-task total in seconds, or the task's tokens across continuations reached it in tokens: `per_task_total`.
2. This build's time reached `SESSION_SECONDS`, or its tokens reached the runaway ceiling: `runaway_ceiling`.
3. The build is under its allowance, or a check is running: it goes on.
4. No progress for the idle limit or longer: `no_progress`.

The ceiling and the per-task total stop a build whatever its progress, also while a check runs. A build under its allowance is never stopped for lack of progress.

Tests: `tests/Core/Build/Domain/BuildStopRuleTest.php` moves a `MockClock` between looks to force each case; `tests/Core/Build/UseCase/RunBuildJob/BuildJobObserverTest.php` covers each figure with a `MockClock` (the usage as the reader gave it, token reports in `build.log` not read, the clock's time, no bundle, a bundle without tips, failure lines in the log, no check running); `tests/Core/Build/UseCase/RunBuildJob/BundleTreesTest.php` builds real bundles with git against a separate input clone (an empty commit, also the first, a commit of only whitespace or blank lines, a new file of only whitespace and a line wrapped across two keep the fingerprint, a commit that changes a file, moves an added line to the end of its file or changes the end of a line longer than git's output chunks changes it, a long line hashes the same each time, a bundle with one, two or 8 tips gives one, a tracked file replaced by a submodule pointer gives one, 4,000 files under 200 directory levels are read growing peak memory by less than 32 MiB, and the empty fingerprint for no bundle, more than 8 tips, two tips of 50 files under 200 directory levels each that fit their room alone but not together, a pack git cannot read, a start the clone lacks, a thin bundle under 1 MiB whose 72 MiB base outgrows the file limit, and 8 MB of `x` lines without a header end, whose observation grows peak memory by less than 32 MiB); `tests/Core/Build/UseCase/RunBuildJob/ChangedFilesTest.php` feeds raw diff output in chunks (an entry split across chunks, a submodule pointer left out, a field that is no entry or output cut short refused, 10,000 files read and 10,001 refused, a field of 64 KiB read and one byte more refused, also when its end arrives in the last chunk, a file turned into a submodule pointer read as removed, files that fill their room exactly read and one byte over refused, the room left lessened by each path plus 256 bytes); `tests/Core/Build/UseCase/RunBuildJob/StrippedBlobsTest.php` feeds `cat-file --batch` output in chunks (a blob split across chunks, a wrapped line hashing the same and a moved line not, two blobs in order, a blob of only whitespace hashing as no file, a missing object, a cut blob and a header over 88 bytes refused, a header of exactly 88 bytes read); `RunBuildJobCommandTest` prints the clock line and the usage and content hash of one scripted build with `-v`; `tests/Core/Build/Domain/BuildObservationTest.php` shows both token figures taken from the caller whatever the usage says, and forged progress in the untrusted part still stopped at the ceiling and the per-task total; `RunBuildJobTest` shows the observation on an ended job's outcome and none for a refused output, and `RunBuildJobCommandTest` the two lines with `-v` and none without; `tests/Core/Build/Domain/BuildLimitsTest.php` covers the refused limits; `tests/Core/Build/Infrastructure/CheckBuildLimitsPassTest.php` covers the values the pass refuses and allows, and `tests/Core/Build/UseCase/RunBuildJob/BuildLimitsConfigTest.php` boots a kernel with other limits and shows `RunBuildJob` holding them. `tests/Core/Build/UseCase/RunBuildJob/RunBuildJobTest.php` and `tests/Core/Build/UseCase/BuildTask/BuildTaskTest.php` record each cause while the job runs and show the bundle handed back and pushed; `BuildTaskTest` also shows each cause in the `build_job` row (passed, and failed with no commit or an uncleared question; the uncleared-question test covers `per_task_total` only, and failed by a job-end failure, `JobEventNotRecorded` or `DockerEngineFailed`) and `stop_cause` null in every row of a run without a stop and in the failed row of an unstopped job-end failure; `RunBuildJobTest` also shows a `DockerEngineFailed` from the gate leaving the branch's cause, a failed prompt removal not hiding the job-end failure and its cause, and `BuildJobEndFailed` carrying the cause, the original message and the original failure, and the branch's next build after it carrying no cause; `tests/Core/Build/UseCase/BuildTask/BuildTaskParksOnSqliteTest.php` shows each cause in the failed row of a job with no commit on the install's database, `runaway_ceiling` in the failed row of a job whose end event was not recorded, and for `no_progress` the cause in the `asked` row of a stopped job that asks a question and in the failed row of one whose question cannot be stored (a refused parking: that case runs on SQLite only, because its trigger is written in SQLite, and is skipped on the other engines); and `tests/Core/Build/UseCase/BuildTask/BuildRunTest.php` shows the payload naming each cause by its value.

`RunBuildJobTest` drives the watch through the build job with a runner that moves a `MockClock` before each look. A build over its allowance is stopped for no progress at the idle limit and not a second before, its bundle and text handed back with `no_progress`. A check running past the idle limit is not stopped; a build idle for the idle limit after its check ended is stopped.

A build under its allowance and one without a readable usage log are not stopped for no progress. One whose commits keep changing content is not stopped, and one idle for the idle limit after its last content change is stopped.

`RunBuildJobTest` also shows a build that keeps making progress past its token allowance not stopped under every limit, and stopped with `runaway_ceiling` when the clock reaches 3000 seconds, not a second before. Token counts at the ceiling or the per-task total bring each stop forward.

A usage log forged to zero, unreadable or removed, with a report of a running command, is still stopped at the ceiling, and with earlier jobs of 7000 seconds, with `per_task_total` at 2000 seconds. A running output the runner refuses is stopped at either time limit too. A refused look (`BuildStopRule::observeNothing()`) is never progress: after a running check it stops with `no_progress` at the idle limit counted from the last readable look. `EarlierBuildJobsTest` covers the earlier figures.

In `RunBuildJobTest` a report not in its exact form shows neither content nor a running command. A missing report after one of content is nothing new, so the stop still comes at the idle limit after that content. A stop the engine did not take leaves no cause, also when the log holds the stop line. So does a stop the engine took after the script had taken its result, so the log holds no stop line.

`BuildTaskParksOnSqliteTest` runs the real `build.sh` with a scripted CLI that commits and then idles, under `tests/Core/Build/WatchedBuildScriptRunner.php`. That runner looks at the output as the runner does, moves a `MockClock` 300 seconds per look from the first report that shows the commit and no command running, and sends the script `SIGUSR1`.

The test shows the looks `[false, false, true]`, the stop line in `build.log`, the commit in the bundle and `no_progress` in the `build_job` row on the install's database. A CLI that breaks git (an invalid line in `.git/config`) once a report shows its commit's fingerprint with its command running, and then ends that command and waits for the stop, gives the same looks and cause: the report that cannot be taken says `idle` with the last fingerprint.

With 1000 seconds per look and a CLI that reports zero tokens, the same runner shows `runaway_ceiling` at the third look, and `per_task_total` at the second after earlier rows of 7000 seconds written through a ledger on the test's clock, each with the commit kept and the cause in the `build_job` row.

`ContainerJobRunnerTest` shows a watched job looked at every 30 seconds, signalled with `SIGUSR1` and never killed when its watcher asks, ending with the output it wrote. One never asked runs to its deadline unsignalled, and one whose waits keep breaking off is looked at once per interval.

One whose running output the runner would refuse is asked about without it and signalled, and one that ended before the engine took its signal (a 409) is not reported as signalled.

`tests/Core/Job/JobOutputDirectoriesTest.php` forces, through a stream wrapper, a file swapped after its check for a link or a named pipe, both refused, a file renamed away between its open and its check, refused under an error handler that throws like the orchestrator's, and a file grown past the limit, refused after one byte more than the limit, while one grown to exactly the limit is read.

`tests/Core/Build/UseCase/RunBuildJob/GitStreamTest.php` runs real processes: 64 MiB printed at full speed arrive whole in small pieces, and input longer than a pipe holds arrives whole. A failed or missing command and a reader that stops early give nothing. A command is killed once its output is refused or its time is over, also after it closed its output, and one that ends after its time gives nothing. A reader that throws leaves no command running.

`GitStreamTest` also covers the environment a command gets: the inherited variables that PHP's `getenv()` lists, with the call's variables over them and without those the call unsets. An empty value stays empty. Names that PHP reads as integer array keys, such as `95821`, are dropped, while numeric-looking names that stay strings, such as `01` and `1e3`, are kept. Inherited names with a `.`, a space or a `[` are missing, because `getenv()` does not list them.
