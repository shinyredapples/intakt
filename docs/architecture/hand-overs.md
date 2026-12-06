# Hand-overs

Part 2 of #349. A hand-over tells the owner that a task needs a person. It labels the issue, comments once and adds a Needs-you item, and it is safe to run again after any stop. Notices through `Plugin/Notifier` are a later part.

## Steps

`Build/UseCase/HandOverTask/HandOverTask::handOver()` takes a `HandedOverTask` (project, issue number and an `OutcomeCause`) and runs four steps in order:

1. A `task_handed_over` row with the project, task and `cause`. It is the Needs-you item.
2. The label `intakt:needs-you` (`HandOverTask::LABEL`), through the GitHub contract `TaskLabels::add()`, which reuses `GitHubLabelWrites`.
3. One comment through `TaskComments::postOnce()`, keyed by the task, so a second post is a no-op.
4. A `hand_over_completed` row.

Both rows carry `HandedOverTask::key()` as their subject: a hash of the length-prefixed project and the number.

## Running it again

A run first looks for `hand_over_completed` and stops if it finds one. Otherwise it skips step 1 when the item exists and repeats the rest, which are idempotent. So a crash between the end of the task and the hand-over, or a failed label or comment, only completes the hand-over: no second item, no second comment, no new build. A failed forge write or ledger append throws `TaskNotHandedOver`.

## The Needs-you item

`ProjectStatuses` reads each `task_handed_over` row as an item of `needs_you` (`task`, `cause`), next to the handed-over heads.

## Not wired yet

No producer calls `HandOverTask` yet: the rework limit still writes its own `task_needs_person` notice (see [Outcome causes](outcome-causes.md)), and the build end records its cause only.

Tests: `HandOverTaskTest` (label, one comment, one item, repeat, failed label, stopped after the item, refused record, two tasks), `GitHubTaskLabelsTest`, and `StatusReadModelTest` (the item).
