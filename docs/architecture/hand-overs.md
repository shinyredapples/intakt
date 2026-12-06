# Hand-overs

Part 2 of #349. A hand-over tells the owner that a task needs a person. It labels the issue, comments once and adds a Needs-you item, and it is safe to run again after any stop. Notices through `Plugin/Notifier` are a later part.

## Steps

`Build/UseCase/HandOverTask/HandOverTask::handOver()` takes a `HandedOverTask` (project, issue number, an `OutcomeCause`, and the pull request and head it was decided on). It refuses an issue number below 1 before any record (`TaskNotHandedOver::notAnIssue()`). It then takes a Symfony Lock per task (`HandedOverTask::lockName()`) without waiting; a held lock throws `TaskNotHandedOver::busy()`. Under the lock it reads the key and runs four steps in order:

1. A `task_handed_over` row with the project, task, `cause`, `change` and `head`. It is the Needs-you item.
2. The label `intakt:needs-you` (`HandOverTask::LABEL`), through the GitHub contract `TaskLabels::add()`, which reuses `GitHubLabelWrites`. GitHub's add-labels endpoint creates a label the repository does not have yet, so setup creates none.
3. One comment through `TaskComments::postOnce()`, keyed by the hand-over, so a second post is a no-op.
4. A `hand_over_completed` row.

## The key

Both rows carry `HandedOverTask::keyAfter()` as their subject: a hash of the length-prefixed project, number and the id of the task's newest `build_step_ended` row (empty before any). The pull request and head are not part of it. So a head a person pushed without a new build gives the same key: no second item and no second comment. A task is handed over again only after Intakt records a new build step for it.

## Running it again

A run first looks for `hand_over_completed` and stops if it finds one; `handOver()` then returns false, and true when this run finished the hand-over. Otherwise it skips step 1 when the item exists and repeats the rest, which are idempotent. So a stop after the item, or a failed label or comment, only completes the hand-over on the next run: no second item, no second comment, no new build. A failed forge write or ledger append throws `TaskNotHandedOver`.

## The caller

`intakt:build:rework` hands the task over once its pull request has a `task_needs_person` row (cause `review_cycles`). `ReworkPullRequest/DueHandOvers::of()` finds that row by project and pull request number and the task through `TaskOfChange::numberOf()`. The command runs it before `DecideRework` and any eligibility check, so a hand-over that stopped anywhere after that row is finished also when CI is green and no review asks for changes (`nothing_to_rework`). When the decision itself writes the row, the command hands over right after it.

Without a `pull_request` build step of this install that names the pull request, the command prints `not handed over: no build of this install names the task of pull request <n>`. It prints `handed over: issue <n> is labelled intakt:needs-you and waits for you` when a run finished the hand-over, or `not handed over: ` and the reason. The build end records its cause only and hands nothing over yet.

## The Needs-you item

`Dashboard/Infrastructure/LedgerHandedOverTasks` reads one `HandOverItem` per hand-over key from its first `task_handed_over` row, until a `build_step_ended` row of the same project and task follows it (a person let the task go on). A `hand_over_completed` row with the same key marks it completed.

The board's Needs you card and the You badge (`WaitingCount`) count these items with the owner notices. The Waiting on you page lists each as `WaitingItem::ofHandOver()` ("Issue 7 of alpha was handed over to you (review_cycles)"), with its project. `ProjectStatuses` reports the same items in `needs_you` (`task`, `cause`), next to the handed-over heads.

The card's text says the issue was labelled and commented on only when the item is completed; before that it says the hand-over is not finished and the label or the comment is not written yet.

Tests: `HandOverTaskTest` (label, one comment, one item, repeat, two heads without a build step between, a new build step, failed label, stopped after the item, refused record, issue 0 and 1, an overlapping hand-over refused as busy), `GitHubTaskLabelsTest`, `ReworkPullRequestCommandTest` (the hand-over at the limit, and a stopped one finished once CI is green), `LedgerHandedOverTasksTest` (the card of a failed label write and of a completed hand-over), `WaitingItemTest`, `WaitingCountTest`, `ShowBoardControllerTest`, `ListWaitingControllerTest` and `StatusReadModelTest`.
