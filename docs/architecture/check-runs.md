# Full check runs per task

Issue #4311 (part 3 of #4280, decision D4 of #2602). This counter shows how many check jobs Intakt's own pre-push check started for a task, and how long those jobs ran. The pre-push check is the step of [`intakt:build:task`](build-task.md) that gates a head before it is pushed. The figures can be compared before and after a change to how builders check.

The pre-push check runs the project's check in a [check job](check-job.md) (for the PHP gate, `composer install` and `bin/check --fast --skip=tests`, every gate of the fast check but the tests). A full check run on this page is one whole run of that job. It is distinct from CI's full `bin/check` on the pushed head, which runs the tests and which this counter does not see.

## Where the figures come from

`CheckHeadInJob`, which runs the job for `RunCheckJob`, reads Symfony's `MonotonicClock` (wired in `config/services.yaml`) right before and right after `JobRunner::run()`. It takes the difference in microseconds and rounds it down to whole seconds once: a job of 0.2 seconds counts 0, one of 60.2 seconds counts 60, and a wall clock set back or forward during the job changes nothing. The result goes into `CheckJobOutcome::$jobSeconds`; a check that ends before a job starts (lost content) leaves it null.

When the ledger does not record the job's end (`job_ended`, `job_start_check_failed` or `job_egress_refused`, all written once the container is gone), `CheckHeadInJob` throws `HandBack/Contract/CheckJobNotRecorded`. It carries the original message and the measured `jobSeconds`. A ledger failure before the container started (the orphan sweep) stays a `JobEventNotRecorded` without seconds.

`PrePushCheck` carries the seconds as `PrePushResult::$checkSeconds`. It keeps them also when it fails the step with `CheckJobNotRecorded`'s message, or because the bundle file cannot be removed after the check. `BuildTask` writes them into the step's `build_step_ended` row as `check_seconds` (see [The ledger](build-task.md#the-ledger)). That is the only thing stored for the counter: no ledger kind, column or table.

`UseCase/CountCheckRuns/CheckRunsOfTask` then reads those rows:

- It asks the ledger for the `build_step_ended` rows whose payload holds `"task":"<n>"`, the way `BuildRun::stepPayload()` writes the task. That text match only narrows the read: the decoded `project`, `task` and `step` fields decide which rows count, so a row of the same task number in another project, or a row whose untrusted text happens to hold the mention, never counts.
- Each `pre_push_check` row with an integer `check_seconds` counts as one full check run, whether the job passed or failed. Its `check_seconds` are summed.

The `job_ended` rows of the check job are not used, because they name neither the task nor the job's start.

## Limits

- A pre-push step that failed before its check job started (a mirror refresh or a bundle file that failed, a refused hand-back, lost content, a job the runner refused) records no `check_seconds`, so it is not counted.
- A check job that ended in another exception (a failing engine, a job event the ledger did not record before the container started) records none either. It is not counted, although it may have run for a while.
- A job whose end the ledger did not record still counts with its seconds, and so does one whose bundle file could not be removed afterwards; both fail the step. A job that hit its time or memory limit ends with a verdict, not an exception, so it counts.
- The regression-test jobs of a `bug` task and the pull request text round are not part of the seconds.
- `pre_push_check` rows recorded before this field existed have no `check_seconds` and are not counted.
- A [check of main's head](check-job.md#check-of-mains-head) (`intakt:check:main`, or the scheduled one) belongs to no task and writes no step row, so it is not counted.
- Only Intakt's own steps are counted: a check a builder runs inside its build job, and CI on the pushed head, are not.

## Tests

- `CheckRunsOfTaskTest`: two check jobs summed, a pre-push step that failed before its job, the job's seconds rather than the step's span, another task, the same number in another project, no check.
- `RunCheckJobTest`, with a `MockClock` the stub runner moves: the job's seconds, also for refused output; 0.2 and 60.2 seconds started late in a second count 0 and 60; a `job_ended` or `job_egress_refused` the ledger did not record still names 60 seconds; a ledger failure before the start names none; none for lost content.
- `PrePushCheckTest`: the seconds kept when the job's end was not recorded or the bundle file cannot be removed, and none when it cannot be written.
- `PrePushResultTest`, `BuildRunTest` and `BuildTaskTest`: the `check_seconds` field present for a job that ran, also after a text miss, and absent after a failed mirror refresh.
- `CountCheckRunsCommandTest`.

## The door

`intakt:build:check-runs <project> <task>` (`UseCase/CountCheckRuns/CountCheckRunsCommand`) prints `check runs <n>` and `check seconds <s>` and exits with 0, also for a task with no rows. A task number that is not a whole number is refused by the console before the ledger is read; a ledger that cannot be read fails the command with the database's error. See the [user manual](../reference/user-manual.md#counting-the-full-check-runs-of-a-task).
