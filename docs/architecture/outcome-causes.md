# Outcome causes

Three producers record a cause today:

1. The build steps (`build_step_ended` rows): a stopped build job, failed checks, a conflict and a question.
2. The rework run limit (`task_needs_person`): review cycles.
3. The owner ask for protected paths (`owner_asked`).

Each outcome that is not a merge and that the code produces today records why, so the allowances and limits can be tuned from the ledger ([Budget and model planner](../design/05-architecture/06-budget-and-model-planner.md)). Outcomes the review and merge paths add once they are built carry no cause yet.

Issue #1571 (part 1 of #349) records the cause; the hand-over (label, comment, Needs-you item) and the notices are parts 2 and 3 and are not built yet.

## The causes

`Build/Contract/OutcomeCause` is a backed enum with seven cases, written into the ledger row of the outcome under the key `cause`:

| Value | Where it is recorded | Written by |
|---|---|---|
| `no_progress` | the failed `build_job` row of a job stopped by the progress stop | `EndedStep::ofBuildJob()`, `EndedStep::of()`, from `BuildStopCause::outcomeCause()` |
| `ceiling` | the failed `build_job` row of a job stopped at the runaway ceiling or the per-task total | the same, for `runaway_ceiling` and `per_task_total` |
| `failed_checks` | a failed `hand_back_check` row whose bundle the hand-back checks refused; a failed `pre_push_check` row whose bundle the check job refused, whose check job did not pass (`failed`, `lost-content`, `not-applied`, `not-merged`, `no-result`, `oom`, `timed-out`), whose bug head's regression tests prove nothing, or whose pull request text was sent back | `HandBackCheck`, `PrePushCheck`, `PullRequestTextCheck` |
| `conflict` | a failed `pre_push_check` row whose check job found the branch conflicting with current main (`conflicts-with-main`); a failed `push` row whose branch conflicts with main | `PrePushCheck::causeOfJob()`, `PushStep` |
| `question` | the `asked` `build_job` row of a parked task, from a build job's question or a bug task missing a part | `EndedStep::asked()`, from `ParkedTasks::park()` |
| `review_cycles` | the `task_needs_person` row of a pull request whose three rework runs are used up | `ReworkRuns::recordLimitReached()` |
| `protected_paths` | the `owner_asked` row of a handed-over head that touches protected paths and waits for the owner | `OwnerAsks::record()` |

## Rules

- The stop cause stays in `stop_cause` beside it: `cause` names what ended the task, `stop_cause` which limit stopped the session. A job that built after a stop passed its step, so its row has a `stop_cause` and no `cause`; when clearing or storing a parked question fails after the job ended, the failed row keeps the `stop_cause` and has no `cause` (`EndedStep::failedAfterBuildJob()`), because the stop did not end the run.
- A failure that judged nothing of the head records no cause: a mirror, clone or job that could not run, a refused lock, a ledger that did not record, a check job whose end event was not recorded, a refused push. Those rows hold no `cause` key.
- In a `build_step_ended` row the key comes right after `stop_cause` and only when there is a cause, so other rows stay as they were written before (`BuildRun::stepPayload()`). The `task_needs_person` and `owner_asked` rows always carry it.
- The value is an enum value only, never text the builder or a model wrote.
- No reader reads `cause` yet; `php bin/console intakt:ledger:events` shows it.

## Tests

- `BuildStopCauseTest`: each stop cause maps to its outcome cause.
- `BuildRunTest`: the cause of a stopped failed job, of a failed job-end after a stop, none for a job that built after a stop or failed after its job ended; a pre-push check's named cause and none without one; the key after `stop_cause`; `question` in the `asked` row; none for another failed step.
- `HandBackCheckTest`: a refused hand-back fails for `failed_checks`. `PushStepTest`: a branch that conflicts with main fails for `conflict`.
- `PrePushCheckTest`: `failed_checks` for the verdicts `failed`, `lost-content`, `timed-out`, `not-merged`, `not-applied` and `no-result`, for a bundle the check job refused and for an unproven bug head, `conflict` for `conflicts-with-main`, none for a pass or an unrecorded job end. `PrePushResultTest`, `PullRequestTextCheckTest`: a sent-back text is `failed_checks`, a round that could not run has no cause.
- `ParkedTasksOnSqliteTest`, `BuildTaskParksOnSqliteTest`: `question` in every `asked` row, `no_progress` or `ceiling` in a stopped job's failed row.
- `ReworkPullRequestCommandTest`: `review_cycles` in the `task_needs_person` row, none in a later refusal. `PublishVerdictTest`: `protected_paths` in the `owner_asked` row.
