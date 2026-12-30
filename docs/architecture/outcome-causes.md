# Outcome causes

Issues #4434 and #4435, parts 1 and 2 of #1571. Every outcome that is not a merge records a cause, so a reader can tell why a task did not end in a merge without parsing a failure text. This page covers the producers that exist today.

## The cause

`Build/Contract/OutcomeCause` is a backed enum: `no_progress`, `ceiling`, `failed_checks`, `conflict`, `question`, `review_cycles`, `review_budget`, `split_tier`, `blocker_merge`, `protected_paths`, and `dependency_bot` (an `owner_asked` row of a bot's head). A build-step cause is written as the `cause` key of a `build_step_ended` row, through `UseCase/BuildTask/EndedStep::$cause` and `BuildRun::stepPayload()`; the others are the `cause` key of a `task_needs_person`, `owner_asked`, `review_cycles_handed_over` or `task_handed_over` row. The key is absent from a row with no cause, and `stop_cause` keeps its meaning beside it.

The owner ask also uses `dependency_change`.

## Producers

Four groups produce causes:

1. **Build steps** (built).
2. **The rework run limit** (built): the review cycles cause, with `task_needs_person`, then the hand-over of the task ([Hand-overs](hand-overs.md)). A rework refused with `review_budget_reached` (#4610) hands the task over with the review budget cause instead, and one refused with `past_split_tier` with the split tier cause; their `rework_refused` rows record none.
3. **The owner ask** (built): the protected paths or the dependency change cause, or the dependency bot cause for a bot's head without protected paths, with `owner_asked`.
4. **The review lane's cycle limit** (built, issue #4590): the review cycles cause, with `review_cycles_handed_over`, when admission, or the round start's second count (issue #4650), hands a head over instead of starting another cycle ([The review cycle limit](lanes.md#the-review-cycle-limit)).

## Build steps

Each cause is set where the step produces the outcome, never guessed from the step name.

| Cause | Written by | Row |
|---|---|---|
| `no_progress` | `OutcomeCause::ofStop()` for `BuildStopCause::NoProgress` and the three stuck patterns (`RepeatedCommand`, `RepeatedError`, `AlternatingActions`), in `EndedStep::of()` and `ofBuildJob()` | `build_job` |
| `ceiling` | the same mapping for `RunawayCeiling` and `PerTaskTotal` | `build_job` |
| `failed_checks` | `HandBackCheck` for a refused bundle, for a pull request text or a remainder that holds a mounted credential or a secret, and for an accepted head above the build size target (`BuildChangeSize`); `PrePushCheck` for a check job verdict that is not a pass or a conflict (`not-merged`, `not-applied`, `no-result`, failed), for a refused hand-back, and for a bug head that adds no regression test or whose new test also passes on the base | `hand_back_check`, `pre_push_check` |
| `conflict` | `PushStep` when the push reports `MainConflicts`; `PrePushCheck` for the `conflicts-with-main` check verdict | `push`, `pre_push_check` |
| `question` | `ParkedTasks`, in the `asked` row written before `task_parked` | `build_job` |

A stopped job whose end failed (`BuildJobEndFailed`) records the cause of its stop too. A failed clone, a mirror failure, a refused push and a text check failure record no cause. The parking fallback row of a task that could not be parked has none either.

Tests: `BuildTaskParksOnSqliteTest` stores `no_progress`, `ceiling`, `failed_checks` (a refused bundle), `conflict` (a pre-push check that conflicts with main) and `question` in SQLite ledger rows. `PrePushCheckTest` covers `failed_checks` for both regression refusals of a bug head and no cause for a proven fix. `PushStepTest` and `BuildTaskTest` cover the push conflict, the hand-back and pre-push causes, and the failures that record none.

## Review cycles and protected paths

| Cause | Written by | Row |
|---|---|---|
| `review_cycles` | `ReworkRuns::recordLimitReached()`, in the notice for the first refusal at the run limit | `task_needs_person` |
| `review_cycles` | `Lanes/UseCase/AdmitToReviewLane/ReviewCycles`, in the row of each hand-over at the review cycle limit | `review_cycles_handed_over` |
| `review_budget` | `ReworkPullRequestCommand`, through `ReworkDecision::handOverCause()`, in the hand-over of a rework refused with `review_budget_reached` | `task_handed_over` |
| `split_tier` | `ReworkPullRequestCommand`, through `ReworkDecision::handOverCause()`, in the hand-over of a rework refused with `past_split_tier` | `task_handed_over` |
| `blocker_merge` | `ReworkPullRequestCommand`, or `InterruptedMergeOfMain` for a killed run, after a [merge of main](build-rework.md#after-a-blocker) that pushed no head | `task_handed_over` |
| `protected_paths` | `OwnerAsks::payloadOf()`, in the row written once per asked head; `EarlyOwnerAsks`, one row per question | `owner_asked` |
| `dependency_bot` | the same row, for a dependency bot's head without protected paths | `owner_asked` |
| `dependency_change` | `EarlyOwnerAsks`, one row per question; the request at the end for a head whose dependency change could not be read | `owner_asked` |

The `rework_refused` rows after the notice record no cause, because the notice is the outcome.

Tests: `ReworkPullRequestCommandTest` covers the cause on the notice, none on a later refusal, `review_budget` on the budget hand-over and `split_tier` on the size hand-over. `PublishVerdictTest` and `FinalAskTest` cover it on the owner ask. `AdmitToReviewLaneTest` covers it on the review lane's hand-over, in the install's SQLite ledger. `OutcomeCauseTest` pins the stored values.
