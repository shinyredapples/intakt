# Full check runs per task

Issue #4311 (part 3 of #4280, decision D4 of #2602). A head is checked in full once, by the step that gates it: the pre-push check of [`intakt:build:task`](build-task.md), which runs the project's check in a [check job](check-job.md). This counter shows how many of those full runs a task took and how long they lasted, so the figures can be compared before and after a change to how builders check.

## Where the figures come from

Nothing new is stored. `UseCase/CountCheckRuns/CheckRunsOfTask` reads the `build_step_ended` rows the build task already writes ([The ledger](build-task.md#the-ledger)):

- It asks the ledger for the `build_step_ended` rows whose payload holds `"task":"<n>"`, the way `BuildRun::stepPayload()` writes the task, and keeps those whose decoded `project` and `task` match.
- Each `pre_push_check` row counts as one full check run, passed or failed.
- Its duration is the row's `recorded_at` minus the `recorded_at` of the `hand_back_check` row of the same run (the `run` field), the step just before it. The durations are summed in whole seconds.

The `job_ended` rows of the check job are not used, because they name neither the task nor the job's start.

## Limits

- A pre-push row is written only after a passed hand-back check, so every counted row has that start in its run. A row without one still counts, with no time added.
- The duration also covers what the step does around the check job: the mirror refresh and the bundle file before it, and for a task labeled `bug` the regression-test runs after it.
- A pre-push step that failed before its check job started (a mirror refresh or a bundle file that failed, or a refused job) still counts as a run, with the short time it took.
- Only Intakt's own steps are counted: a check a builder runs inside its build job, and CI on the pushed head, are not.

## The door

`intakt:build:check-runs <project> <task>` (`UseCase/CountCheckRuns/CountCheckRunsCommand`) prints `check runs <n>` and `check seconds <s>` and exits with 0, also for a task with no rows. A task number that is not a whole number is refused by the console before the ledger is read; a ledger that cannot be read fails the command with the database's error. See the [user manual](../reference/user-manual.md#counting-the-full-check-runs-of-a-task).
