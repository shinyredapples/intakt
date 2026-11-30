# Full check runs per task

Issue #4311 (part 3 of #4280, decision D4 of #2602). This counter shows how many check jobs Intakt's own pre-push check (the step of [`intakt:build:task`](build-task.md) that gates a head before it is pushed) started for a task, and how long those jobs ran, so the figures can be compared before and after a change to how builders check. The check job runs the project's check in a [check job](check-job.md) (for the PHP gate, `composer install` and `bin/check --fast`). It is distinct from CI's full `bin/check` on the pushed head, which this counter does not see.

## Where the figures come from

`RunCheckJob` reads the clock (`ClockInterface`) right before and right after `JobRunner::run()` and puts the difference, in whole seconds, into `CheckJobOutcome::$jobSeconds`; a check that ends before a job starts (lost content) leaves it null. `PrePushCheck` carries it as `PrePushResult::$checkSeconds`, and `BuildTask` writes it into the step's `build_step_ended` row as `check_seconds` (see [The ledger](build-task.md#the-ledger)). That is the only thing stored for the counter: no ledger kind, column or table.

`UseCase/CountCheckRuns/CheckRunsOfTask` then reads those rows:

- It asks the ledger for the `build_step_ended` rows whose payload holds `"task":"<n>"`, the way `BuildRun::stepPayload()` writes the task. That text match only narrows the read: the decoded `project`, `task` and `step` fields decide which rows count, so a row of the same task number in another project, or a row whose untrusted text happens to hold the mention, never counts.
- Each `pre_push_check` row with an integer `check_seconds` counts as one full check run, whether the job passed or failed. Its `check_seconds` are summed.

The `job_ended` rows of the check job are not used, because they name neither the task nor the job's start.

## Limits

- A pre-push step that failed before its check job started (a mirror refresh or a bundle file that failed, a refused hand-back, lost content, a job the runner refused) records no `check_seconds`, so it is not counted.
- A check job that ended in an exception (a failing engine, a job event the ledger did not record) records none either, so it is not counted although it may have run for a while. A job that hit its time or memory limit ends with a verdict, not an exception, so it counts.
- The regression-test jobs of a `bug` task and the pull request text round are not part of the seconds.
- `pre_push_check` rows recorded before this field existed have no `check_seconds` and are not counted.
- Only Intakt's own steps are counted: a check a builder runs inside its build job, and CI on the pushed head, are not.

## Tests

`CheckRunsOfTaskTest` (two check jobs summed, a pre-push step that failed before its job, the job's seconds rather than the step's span, another task, the same number in another project, no check), `RunCheckJobTest` (a `MockClock` the stub runner moves: the job's seconds, also for refused output; none for lost content), `PrePushCheckTest`, `PrePushResultTest`, `BuildRunTest` and `BuildTaskTest` (the `check_seconds` field present for a job that ran, also after a text miss, and absent after a failed mirror refresh), and `CountCheckRunsCommandTest`.

## The door

`intakt:build:check-runs <project> <task>` (`UseCase/CountCheckRuns/CountCheckRunsCommand`) prints `check runs <n>` and `check seconds <s>` and exits with 0, also for a task with no rows. A task number that is not a whole number is refused by the console before the ledger is read; a ledger that cannot be read fails the command with the database's error. See the [user manual](../reference/user-manual.md#counting-the-full-check-runs-of-a-task).
