# Hand-overs

Part 2 of #349. A hand-over tells the owner that a task needs a person. It labels the issue, comments once and adds a Needs-you item, and it is safe to run again after any stop. Notices through `Plugin/Notifier` are a later part.

## Steps

`Build/UseCase/HandOverTask/HandOverTask::handOver()` takes a `HandedOverTask` (project, issue number, an `OutcomeCause`, the pull request and head it was decided on, and `stoppedAfter`, see [An earlier stop](#an-earlier-stop)).

It refuses an issue number below 1 before any record (`TaskNotHandedOver::notAnIssue()`). It then takes a Symfony Lock per task (`HandedOverTask::lockName()`) without waiting; a held lock throws `TaskNotHandedOver::busy()`. Under the lock it reads the key and runs four steps in order:

1. A `task_handed_over` row with the project, task, `cause`, `change` and `head`. It is the Needs-you item.
2. The label `intakt:needs-you` (`HandOverTask::LABEL`), through the GitHub contract `TaskLabels::add()`, which reuses `GitHubLabelWrites`. GitHub's add-labels endpoint creates a label the repository does not have yet, so setup creates none.
3. One comment through `TaskComments::postOnce()`, keyed by the hand-over, so a second post is a no-op.
4. A `hand_over_completed` row.

## The key

Both rows carry `HandedOverTask::keyAfter()` as their subject: a hash of the length-prefixed project, number and the id of the task's newest `build_step_ended` row (empty before any). The pull request and head are not part of it. So a head a person pushed without a new build gives the same key: no second item and no second comment. A task is handed over again only after Intakt records a new build step for it.

## Running it again

A run first looks for `hand_over_completed` and stops if it finds one; `handOver()` then returns false, and true when this run finished the hand-over. Otherwise it skips step 1 when the item exists and repeats the rest, which are idempotent. So a stop after the item, or a failed label or comment, only completes the hand-over on the next run: no second item, no second comment, no new build. A failed forge write or ledger append throws `TaskNotHandedOver`.

## An earlier stop

`stoppedAfter` is null when the caller stops the task now. A `HandedOverTask` with a `stoppedAfter` is a recovery: it names the build step that was the task's newest when an earlier request stopped it (empty before any).

Under the lock, `handOver()` compares it with the task's newest build step now (`HandedOverTask::isBuiltOnSince()`). When they differ, the task was built on since the stop, so the stop is over: `handOver()` writes nothing and returns false, unless a `task_handed_over` row under the current key exists, which it then finishes as above. `HandedOverTask::stoppedNow()` drops `stoppedAfter` for a caller that stops the task now.

## The caller

`intakt:build:rework` hands the task over from the `task_needs_person` row of its pull request (cause `review_cycles`), which is written once per pull request.

`ReworkPullRequest/DueHandOvers::of()` finds the newest such row by project and pull request number, and only when its `change` is that number's pull request in the project's configured repository (`ConfiguredRepositories::nameOf()`, compared through `ChangeAddress::sameChange()`). So a row written while the project pointed at another repository makes nothing due; a project without a configured repository skips this check.

It finds the task through `TaskOfChange::numberOf()`, and sets `stoppedAfter` to the task's newest `build_step_ended` row before the notice, from one ordered read of both kinds.

The command hands over in two places:

- **Before `DecideRework` and any eligibility check, recovery only.** It passes the task with its `stoppedAfter`. A hand-over that stopped anywhere after the notice is finished, also when CI is green and no review asks for changes (`nothing_to_rework`): either the notice is newer than the task's newest build step, or a `task_handed_over` row under the current key has no `hand_over_completed`. A notice the task was built on since hands nothing over here.
- **After a `run_limit_reached` refusal**, unless the recovery just finished a hand-over or failed at one. It passes `stoppedNow()`, whatever the notice's age, because the notice is not written again on later refusals. So a task that was built on and is refused at the limit again gets one new hand-over, and a repeated refusal finds it completed.

Without a `pull_request` build step of this install that names the pull request, the command prints `not handed over: no build of this install names the task of pull request <n>`. It prints `handed over: issue <n> is labelled intakt:needs-you and waits for you` when a run finished the hand-over, or `not handed over: ` and the reason. The build end records its cause only and hands nothing over yet.

## The Needs-you item

`Dashboard/Infrastructure/LedgerHandedOverTasks` reads one `HandOverItem` per hand-over key from its first `task_handed_over` row, until a `build_step_ended` row of the same project and task follows it (a person let the task go on). A `hand_over_completed` row with the same key marks it completed.

The board's Needs you card and the You badge (`WaitingCount`) count these items with the owner notices. The Waiting on you page lists each as `WaitingItem::ofHandOver()` ("Issue 7 of alpha was handed over to you (review_cycles)"), with its project. `ProjectStatuses` reports the same items in `needs_you` (`task`, `cause`), next to the handed-over heads.

The card's text says the issue was labelled and commented on only when the item is completed; before that it says the hand-over is not finished and the label or the comment is not written yet.

Tests: `HandOverTaskTest` (label, one comment, one item, repeat, two heads without a build step between, a new build step, failed label, stopped after the item, refused record, issue 0 and 1, an overlapping hand-over refused as busy) and `GitHubTaskLabelsTest`.

Tests of the caller: `ReworkPullRequestCommandTest` (the hand-over at the limit, a stopped one finished once CI is green, no hand-over of a task built on since when nothing stops it, and one new hand-over when it is refused at the limit again), `DueHandOversTest` (an old notice after a new build step, a task stopped now, a second hand-over finished by the recovery, a notice of another repository, another spelling and no configured repository).

Tests of the item: `LedgerHandedOverTasksTest` (the card of a failed label write and of a completed hand-over), `WaitingItemTest`, `WaitingCountTest`, `ShowBoardControllerTest`, `ListWaitingControllerTest` and `StatusReadModelTest`.
