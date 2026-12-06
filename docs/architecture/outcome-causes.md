# Outcome causes

Issue #4434, part 1 of 2 of #1571. Every outcome that is not a merge records a cause, so a reader can tell why a task did not end in a pull request without parsing a failure text. This page covers the producers that exist today.

## The cause

`Build/Contract/OutcomeCause` is a backed enum with the causes the build steps produce: `no_progress`, `ceiling`, `failed_checks`, `conflict` and `question`. The review cycles and protected paths causes are added by the code that produces them. A cause is written as the `cause` key of a `build_step_ended` row, through `UseCase/BuildTask/EndedStep::$cause` and `BuildRun::stepPayload()`. The key is absent from a row with no cause, and `stop_cause` keeps its meaning beside it.

## Producers

Three groups produce causes:

1. **Build steps** (built).
2. **The rework run limit** (not built yet): the review cycles cause, with `task_needs_person`.
3. **The owner ask for protected paths** (not built yet): the protected paths cause, with `owner_asked`.

## Build steps

Each cause is set where the step produces the outcome, never guessed from the step name.

| Cause | Written by | Row |
|---|---|---|
| `no_progress` | `OutcomeCause::ofStop()` for `BuildStopCause::NoProgress` and the three stuck patterns (`RepeatedCommand`, `RepeatedError`, `AlternatingActions`), in `EndedStep::of()` and `ofBuildJob()` | `build_job` |
| `ceiling` | the same mapping for `RunawayCeiling` and `PerTaskTotal` | `build_job` |
| `failed_checks` | `HandBackCheck` for a refused bundle; `PrePushCheck` for a check job verdict that is not a pass or a conflict (`not-merged`, `not-applied`, `no-result`, failed), for a refused hand-back, and for a bug head that adds no regression test or whose new test also passes on the base | `hand_back_check`, `pre_push_check` |
| `conflict` | `PushStep` when the push reports `MainConflicts`; `PrePushCheck` for the `conflicts-with-main` check verdict | `push`, `pre_push_check` |
| `question` | `ParkedTasks`, in the `asked` row written before `task_parked` | `build_job` |

A stopped job whose end failed (`BuildJobEndFailed`) records the cause of its stop too. A failed clone, a mirror failure, a refused push and a text check failure record no cause. The parking fallback row of a task that could not be parked has none either.

Tests: `BuildTaskParksOnSqliteTest` stores `no_progress`, `ceiling`, `failed_checks` (a refused bundle), `conflict` (a pre-push check that conflicts with main) and `question` in SQLite ledger rows. `PrePushCheckTest` covers `failed_checks` for both regression refusals of a bug head and no cause for a proven fix. `PushStepTest` and `BuildTaskTest` cover the push conflict, the hand-back and pre-push causes, and the failures that record none.
